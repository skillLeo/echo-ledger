//! The open card, the sentence to say and the deal of this call: when they come, what they may stand on, and that they go
//! before it changes (contract, sections 2 and 6).

use std::collections::HashSet;

use serde::Serialize;
use serde_json::Value;

use super::line::{is_line_open, is_said, is_used};
use super::places::{at, overlap, units};
use super::secrets::{Secret, is_own};
use super::{Keeper, Phase};
use crate::facts;
use crate::input::{Away, By, FromChecks, FromDeal, MadeFrom, Reason};
use crate::record::{
    Agreed, AgreedItem, AgreedState, Card, CardLevel, Checks, Deal, Fact, Level, Line, Moment, Names, Offer, OfferState, Proof, Purpose, Say, Side, State, Why, Worth,
};

/// Between two new cards, and as long as a card may wait for its turn. A question and a changed price never wait, and no
/// other card waits because of them: with a question every 15 s nothing else would ever come.
const BETWEEN_MS: u64 = 20_000;
/// "What did I miss?" looks back so far, and has so many points at most.
const MISSED_MS: u64 = 60_000;
const MISSED_POINTS: usize = 3;

pub struct Help {
    card: Option<OpenCard>,
    waiting: Vec<WaitingCard>,
    /// When the last new card came.
    last: Option<u64>,
    /// Cards that were on the screen, those our user has answered, and sentences.
    shown: HashSet<String>,
    answered: HashSet<String>,
    said: HashSet<String>,
    say: Option<Say>,
    /// Sentences whose card waits.
    says: Vec<Say>,
    /// Answers that have left the strip. The side panel shows them until they are taken back (section 6.2).
    answers: Vec<Say>,
    deal: Agreed,
    /// What our user did by hand with the last read back. The relay may not know it yet.
    by_hand: Option<ByHand>,
    /// What our user's own rules hold, and no sentence may.
    pub(super) secrets: Vec<Secret>,
}

struct OpenCard {
    card: Card,
    since: u64,
}

struct WaitingCard {
    card: Card,
    until: u64,
    /// It was open already, and a question took its place for a moment.
    is_back: bool,
}

#[derive(Clone, Copy, PartialEq)]
enum ByHand {
    Stopped,
    TheySaidYes,
}

impl ByHand {
    /// Whether a deal in this state was made before. Only our user starts a read back, and then this is forgotten.
    fn is_after(self, state: AgreedState) -> bool {
        matches!(state, AgreedState::ReadingBack | AgreedState::WaitingThem | AgreedState::WaitingMe) || (self == ByHand::Stopped && state == AgreedState::Agreed)
    }
}

impl Default for Help {
    fn default() -> Self {
        Help {
            card: None,
            waiting: Vec::new(),
            last: None,
            shown: HashSet::new(),
            answered: HashSet::new(),
            said: HashSet::new(),
            say: None,
            says: Vec::new(),
            answers: Vec::new(),
            deal: Agreed { state: AgreedState::None, agreed_at: None, file_id: None, items: Vec::new() },
            by_hand: None,
            secrets: Vec::new(),
        }
    }
}

/// A question and a changed price: "at most one new card in 20 seconds, except checks 7 and 1".
fn never_waits(card: &Card) -> bool {
    matches!(card.check, 1 | 7)
}

/// The most important first: a question, then what changed in the deal, a deadline, a day off, a hint.
pub fn rank(card: &Card) -> usize {
    [7, 1, 2, 3, 4, 6, 5, 9, 8].iter().position(|check| *check == card.check).unwrap_or(9)
}

impl Help {
    /// When this card may take the place on the screen.
    fn turn_of(&self, waiting: &WaitingCard) -> u64 {
        let after_last = self.last.filter(|_| !waiting.is_back && !never_waits(&waiting.card)).map_or(0, |last| last + BETWEEN_MS);
        let after_open = self.card.as_ref().filter(|open| rank(&waiting.card) >= rank(&open.card)).map_or(0, |open| open.since + BETWEEN_MS);
        after_last.max(after_open)
    }

    pub fn due(&self, now: u64) -> Option<u64> {
        self.waiting.iter().map(|waiting| self.turn_of(waiting).min(waiting.until)).filter(|due| *due > now).min()
    }

    /// Nothing waits for its turn any more.
    pub fn forget_waiting(&mut self) {
        self.waiting.clear();
        self.says.clear();
    }

    pub fn deal(&self) -> &Agreed {
        &self.deal
    }

    pub fn card(&self) -> Option<&Card> {
        self.card.as_ref().map(|open| &open.card)
    }

    pub fn sentence(&self) -> Option<&Say> {
        self.say.as_ref()
    }
}

#[derive(Serialize)]
struct CardIn<'a> {
    card: &'a Card,
}

#[derive(Serialize)]
struct CardGone<'a> {
    card_id: &'a str,
    reason: Reason,
}

#[derive(Serialize)]
struct SayGone<'a> {
    id: &'a str,
    reason: Reason,
}

/// Something of a line: what a card, a sentence or a point of the deal stands on.
#[derive(Clone, Copy)]
struct Ground<'a> {
    line_id: &'a str,
    fact_id: Option<&'a str>,
    quote: Option<&'a str>,
}

impl<'a> From<&'a Why> for Ground<'a> {
    fn from(why: &'a Why) -> Self {
        Ground { line_id: &why.line_id, fact_id: why.fact_id.as_deref(), quote: None }
    }
}

fn in_this_call(proof: &Proof) -> Option<Ground<'_>> {
    match proof {
        Proof::ThisCall { line_id, fact_id, quote, .. } => Some(Ground { line_id, fact_id: fact_id.as_deref(), quote: Some(quote) }),
        _ => None,
    }
}

fn grounds_of(card: &Card) -> Vec<Ground<'_>> {
    card.why.iter().map(Ground::from).chain(card.proof.iter().flatten().filter_map(in_this_call)).collect()
}

/// An answer stands on what it quotes from this call too, not only on the line that asked for it.
fn grounds_of_words(say: &Say) -> impl Iterator<Item = Ground<'_>> {
    let why = (!is_on_sources(say)).then(|| Ground::from(&say.why));
    why.into_iter().chain(say.sources.iter().filter_map(in_this_call))
}

/// An answer to a question about no line. The line in its `why` only says when our user asked (section 6.2).
fn is_on_sources(say: &Say) -> bool {
    say.purpose == Purpose::Answer && !say.sources.is_empty() && say.why.fact_id.is_none()
}

/// With any other reason a sentence only leaves the strip, and the side panel keeps an answer (section 6.2).
fn is_taken_back(reason: Reason) -> bool {
    matches!(reason, Reason::FactChanged | Reason::LineGone | Reason::FileChanged | Reason::Wrong)
}

/// What happens to a line: its next record, or nothing when it goes.
struct Step<'a> {
    before: &'a Line,
    next: Option<&'a Line>,
    /// It may say the opposite from now on, so nothing is used of it (section 2, rule 5). Only what asks about an open fact stays.
    is_unsure: bool,
    /// The facts that will have another state or value, as they were.
    changed: Vec<&'a Fact>,
}

impl<'a> Step<'a> {
    fn new(before: &'a Line, next: Option<&'a Line>) -> Self {
        let is_changed = |old: &&Fact| {
            let now = next.and_then(|next| next.facts.iter().find(|fact| fact.id == old.id));
            now.is_none_or(|now| (now.state, &now.value, &now.unit, &now.per) != (old.state, &old.value, &old.unit, &old.per))
        };
        let is_unsure = next.is_some_and(|next| next.facts.iter().any(is_line_open));
        Step { before, next, is_unsure, changed: before.facts.iter().filter(is_changed).collect() }
    }

    /// "What did I miss?" tells of whole lines: a clear fact of one of them that is doubted now is enough.
    fn takes_points(&self, say: &Say) -> bool {
        let is_other = |next: &Line| self.is_unsure || next.shown.text != self.before.shown.text || self.changed.iter().any(|fact| fact.state == State::Clear);
        say.points.iter().any(|point| point.line_id == self.before.id) && self.next.is_none_or(is_other)
    }

    /// Whether something that stands on this ground has to go first.
    fn takes(&self, ground: Ground) -> bool {
        if ground.line_id != self.before.id {
            return false;
        }
        let Some(next) = self.next else { return true };
        let asks = || next.facts.iter().any(|fact| fact.state == State::Ask && Some(fact.id.as_str()) == ground.fact_id);
        if self.is_unsure && !asks() {
            return true;
        }
        if let Some(id) = ground.fact_id {
            return self.changed.iter().any(|fact| fact.id == id);
        }
        match ground.quote {
            None => next.shown.text != self.before.shown.text,
            Some(quote) => {
                let place = place_of_quote(&self.before.shown.text, quote);
                place.is_some_and(|place| self.changed.iter().any(|fact| overlap(fact.in_shown, place))) || !next.shown.text.contains(quote)
            }
        }
    }
}

/// Whether a card shows what the fact of its line says now. What a number without a unit is, money or a part, is for the checks
/// to say; "a month" beside it is a fact of its own. And of "the 28th" the check has worked out the month and the year: that is the same day.
fn is_worth_of(now: &Worth, fact: &Fact, line: &Line) -> bool {
    let is_day = || {
        let said = Worth { kind: fact.kind.clone(), value: fact.value.clone(), unit: fact.unit.clone(), per: None, names: None };
        fact.kind == "date" && facts::same_worth(now, &said)
    };
    let is_value = if fact.kind == "number" && now.kind != "number" {
        now.value == fact.value
    } else {
        now.kind == fact.kind && (is_day() || facts::same(&Fact { value: now.value.clone(), unit: now.unit.clone(), ..fact.clone() }, fact))
    };
    let is_said_so = |per: &String| fact.per.as_ref() == Some(per) || line.facts.iter().any(|fact| fact.kind == "per" && fact.state == State::Clear && fact.value.as_ref().and_then(Value::as_str) == Some(per));
    is_value && now.per.as_ref().is_none_or(is_said_so)
}

/// Nothing is read back or agreed any more: the points are as good as when they were said.
pub(super) fn nothing_is_agreed(deal: &mut Agreed) {
    (deal.state, deal.agreed_at) = (AgreedState::Draft, None);
    for offer in deal.items.iter_mut().filter_map(|item| item.offer.as_mut()) {
        offer.state = OfferState::Proposed;
    }
}

fn place_of_quote(text: &str, quote: &str) -> Option<[usize; 2]> {
    let from = units(&text[..text.find(quote)?]);
    Some([from, from + units(quote)])
}

pub(super) fn is_rule(proof: &Proof) -> bool {
    matches!(proof, Proof::Rule { .. })
}

pub(super) fn texts_of(names: &Names) -> [(&str, &str); 3] {
    [(&names.en, "en"), (&names.ar, "ar"), (&names.ur, "ur")]
}

impl Keeper {
    // ---- what may be used

    /// The line, when this ground may be used: settled, clear and said, and nothing is open that may be a "not" or a yes. `asks`:
    /// a question may name a fact that is open.
    fn used(&self, ground: Ground, asks: bool) -> Option<&Line> {
        let i = *self.by_id.get(ground.line_id)?;
        let entry = &self.lines[i];
        let line = &entry.line;
        if entry.phase != Phase::Settled || !is_used(line) {
            return None;
        }
        if let Some(id) = ground.fact_id {
            let fact = entry.fact(id)?;
            if asks && fact.state == State::Ask {
                return Some(line);
            }
            if fact.state != State::Clear || !is_said(fact) {
                return None;
            }
        }
        (!self.may_be_turned(i)).then_some(line)
    }

    /// Whether the line may say the opposite: it was cut off, a "not" or a yes in it is open, or somebody heard one that has no place in
    /// its record.
    pub(super) fn may_be_turned(&self, i: usize) -> bool {
        let entry = &self.lines[i];
        entry.line.cut || entry.is_unsure || entry.line.facts.iter().any(is_line_open)
    }

    /// A mark of the ears' vote on an ordinary word ([`crate::input::FactNews::vote`]). It is a hint beside the word, and today's rules
    /// have never read one: nothing stands on it and nothing goes because of it, no proof, no card, no sentence and no point of a deal.
    /// The relay reads the line without it too, so both come to the same deal.
    pub(super) fn is_quiet(&self, fact: &Fact) -> bool {
        fact.kind == "word" && self.voted.contains(&fact.id)
    }

    /// Whether a proof from this call says what its line says, and a page of the web has a safe address.
    fn is_proof(&self, proof: &Proof) -> bool {
        if let Proof::Web { url, .. } = proof {
            return url.starts_with("https://");
        }
        let Proof::ThisCall { start_ms, end_ms, said_by, quote, quote_lang, .. } = proof else { return true };
        let Some(line) = in_this_call(proof).and_then(|ground| self.used(ground, false)) else { return false };
        let Some(place) = place_of_quote(&line.shown.text, quote) else { return false };
        let is_open = line.facts.iter().any(|fact| fact.state != State::Clear && !self.is_quiet(fact) && overlap(fact.in_shown, place));
        let is_inside = start_ms < end_ms && *start_ms >= line.start_ms && line.end_ms.is_some_and(|end| *end_ms <= end);
        *said_by == line.side && is_inside && line.lang.as_ref().is_none_or(|lang| lang == quote_lang) && !is_open
    }

    fn is_settled(&self, line_id: &str) -> bool {
        self.by_id.get(line_id).is_some_and(|i| self.lines[*i].phase == Phase::Settled)
    }

    /// Whether a line still says exactly what a result was made from.
    fn is_unchanged(&self, made: &MadeFrom) -> bool {
        self.by_id.get(&made.line_id).is_some_and(|i| self.lines[*i].line.shown.text == made.text)
    }

    /// Whether a card or the deal still fits lines whose text changed after it was made: the words of every fact it names stood
    /// in its text too. Quotes are looked for in the present text anyway.
    fn is_about(&self, made_from: &[MadeFrom], grounds: &[Ground]) -> bool {
        made_from.iter().all(|made| {
            let Some(line) = self.by_id.get(&made.line_id).map(|i| &self.lines[*i].line) else { return false };
            self.is_unchanged(made)
                || grounds.iter().filter(|ground| ground.line_id == line.id).all(|ground| match ground.fact_id {
                    Some(id) => line.facts.iter().find(|fact| fact.id == id).and_then(|fact| at(&line.shown.text, fact.in_shown)).is_some_and(|words| made.text.contains(words)),
                    None => ground.quote.is_some(),
                })
        })
    }

    fn is_of_this_file(&mut self, file_id: Option<&String>) -> bool {
        let is_it = file_id.is_none_or(|file| self.state.file_id.as_ref() == Some(file));
        self.counts.other_file += u64::from(!is_it);
        is_it
    }

    /// Whether there is anything to help with now.
    fn wants_help(&self) -> bool {
        self.state.level != Level::Captions && matches!(self.state.state, Moment::Before | Moment::Live | Moment::Paused)
    }

    // ---- cards

    /// A card from the checks, new or changed.
    pub(super) fn card(&mut self, from: FromChecks<Card>) {
        let FromChecks { made_from, item: mut card } = from;
        if !self.wants_help() {
            self.counts.late += 1;
            return;
        }
        if !self.is_of_this_file(card.file_id.as_ref()) {
            return;
        }
        // Always private, also when its maker forgot to say so.
        card.private |= is_own(&card) || self.card_tells(&card);
        if !self.is_right(&card) || !self.is_about(&made_from, &grounds_of(&card)) {
            self.counts.old_text += 1;
            return;
        }
        self.offer_card(card);
    }

    pub(super) fn offer_card(&mut self, mut card: Card) {
        if self.help.answered.contains(&card.id) {
            self.counts.late += 1;
            return;
        }
        let now = self.now.steady_ms;
        card.since_ms = None;
        if let Some(open) = self.help.card.as_mut().filter(|open| open.card.id == card.id) {
            card.since_ms = open.card.since_ms;
            if card != open.card {
                open.card = card.clone();
                self.send("check.card", &CardIn { card: &card });
            }
            return;
        }
        let until = now + BETWEEN_MS;
        match self.help.waiting.iter_mut().find(|waiting| waiting.card.id == card.id) {
            Some(waiting) => (waiting.card, waiting.until) = (card, until),
            None => self.help.waiting.push(WaitingCard { card, until, is_back: false }),
        }
    }

    fn is_right(&self, card: &Card) -> bool {
        let Some(why) = &card.why else { return false };
        let Some(line) = self.used(Ground::from(why), card.check == 7) else { return false };
        let proof = card.proof.as_deref().unwrap_or_default();
        let var = |name: &str| card.vars.as_ref().and_then(|vars| vars.get(name)).cloned();
        let needs_proof = matches!(card.check, 1..=6 | 9);
        let fact = why.fact_id.as_ref().and_then(|id| line.facts.iter().find(|fact| fact.id == *id));
        let now = var("now").and_then(|now| serde_json::from_value::<Worth>(now).ok()).filter(|now| now.value.is_some() && matches!(card.check, 1 | 2 | 6));
        let is_its_value = now.is_none_or(|now| fact.is_some_and(|fact| is_worth_of(&now, fact, line)));
        let is_agreed = card.check != 9 || {
            let ids = var("item_ids").and_then(|ids| ids.as_array().cloned()).unwrap_or_default();
            let deal = &self.help.deal;
            deal.state == AgreedState::Agreed && !ids.is_empty() && ids.iter().all(|id| deal.items.iter().any(|item| id.as_str() == Some(item.id.as_str())))
        };
        (1..=9).contains(&card.check) && !(needs_proof && proof.is_empty()) && proof.iter().all(|proof| self.is_proof(proof)) && is_its_value && is_agreed
    }

    /// "Not sure I heard this": it comes with every open question.
    pub(super) fn question_card(&mut self, i: usize, fact_id: &str) {
        let entry = &self.lines[i];
        if !is_used(&entry.line) || !self.wants_help() {
            return;
        }
        let card = Card {
            id: format!("ask-{fact_id}-{}", entry.round(fact_id)),
            check: 7,
            level: CardLevel::Red,
            title_key: "check.not_sure".to_string(),
            topic: None,
            vars: None,
            proof: None,
            private: false,
            trial: false,
            file_id: None,
            why: Some(Why { line_id: entry.line.id.clone(), fact_id: Some(fact_id.to_string()) }),
            since_ms: None,
        };
        self.offer_card(card);
    }

    /// Shows the next card when its turn has come.
    pub(super) fn next_card(&mut self) {
        let now = self.now.steady_ms;
        let help = &mut self.help;
        help.waiting.retain(|waiting| waiting.until > now);
        help.says.retain(|say| say.card_id.as_ref().is_some_and(|id| help.waiting.iter().any(|waiting| waiting.card.id == *id)));
        let Some(k) = (0..help.waiting.len()).filter(|k| help.turn_of(&help.waiting[*k]) <= now).min_by_key(|k| rank(&help.waiting[*k].card)) else { return };
        let WaitingCard { mut card, is_back, .. } = help.waiting.remove(k);
        if let Some(open) = help.card.take() {
            // A question takes the place of another card only for a moment.
            if card.check == 7 && open.card.check != 7 && open.since + BETWEEN_MS > now {
                help.waiting.push(WaitingCard { card: Card { since_ms: None, ..open.card.clone() }, until: now + BETWEEN_MS, is_back: true });
            }
            self.send("check.gone", &CardGone { card_id: &open.card.id, reason: Reason::Replaced });
        }
        card.since_ms = Some(self.at_ms);
        card.private |= self.card_tells(&card);
        self.send("check.card", &CardIn { card: &card });
        let help = &mut self.help;
        if !is_back && !never_waits(&card) {
            help.last = Some(now);
        }
        help.shown.insert(card.id.clone());
        let say = help.says.iter().position(|say| say.card_id.as_ref() == Some(&card.id)).map(|k| help.says.remove(k));
        help.card = Some(OpenCard { card, since: now });
        // More of our user's rules may be known now than when the sentence came.
        match say {
            Some(say) if self.say_tells(&say, self.help.deal()) => self.counts.old_text += 1,
            Some(say) => self.show_say(say),
            None => {}
        }
    }

    /// The checks take a card back.
    pub(super) fn card_gone(&mut self, away: &Away) {
        self.help.waiting.retain(|waiting| waiting.card.id != away.id);
        self.close_card(&away.id, away.reason);
    }

    /// Our user has answered a card, and it never comes again. A question may have taken its place, or another card, in the
    /// moment they did. `false`: it was never there, or they had answered it already.
    pub(super) fn answer_card(&mut self, id: &str, reason: Reason) -> bool {
        if !self.help.shown.contains(id) || !self.help.answered.insert(id.to_string()) {
            return false;
        }
        self.help.waiting.retain(|waiting| waiting.card.id != id);
        self.close_card(id, reason);
        true
    }

    fn close_card(&mut self, id: &str, reason: Reason) {
        if self.help.card().is_some_and(|card| card.id == id) {
            self.help.card = None;
            self.send("check.gone", &CardGone { card_id: id, reason });
        }
    }

    /// Nobody will answer what is open.
    pub(super) fn drop_card(&mut self) {
        if let Some(id) = self.help.card().map(|card| card.id.clone()) {
            self.close_card(&id, Reason::Expired);
        }
        self.help.forget_waiting();
    }

    /// Another day of the week on the card: only one that is there, and that is good for both sides.
    pub(super) fn may_take_day(&self, card_id: &str, date: &str) -> bool {
        let days = self.help.card().filter(|card| card.id == card_id && card.check == 4).and_then(|card| card.vars.as_ref()?.get("days")?.as_array());
        days.is_some_and(|days| days.iter().any(|day| day.get("date").and_then(Value::as_str) == Some(date) && day.get("off").and_then(Value::as_bool) == Some(false)))
    }

    // ---- sentences

    /// The points of "What did I miss?" that may be shown, with the line of the newest one. `false`: there is none, or the
    /// sentence carries more than points. A source could bring one of our user's own rules.
    fn missed(&self, say: &mut Say, made_from: &[MadeFrom]) -> bool {
        // Nobody can see any more that something was still open when the point was written.
        let line_of = |id: &str| self.used(Ground { line_id: id, fact_id: None, quote: None }, false).filter(|line| line.facts.iter().all(|fact| fact.state == State::Clear || self.is_quiet(fact)));
        say.points.retain(|point| {
            let is_recent = |line: &Line| line.end_ms.is_some_and(|end| end + MISSED_MS >= self.at_ms);
            line_of(&point.line_id).is_some_and(is_recent) && made_from.iter().any(|made| made.line_id == point.line_id && self.is_unchanged(made))
        });
        say.points.sort_by_key(|point| line_of(&point.line_id).map(|line| line.start_ms));
        let Some(newest) = say.points.last() else { return false };
        say.why = Why { line_id: newest.line_id.clone(), fact_id: None };
        let has_more = say.text.is_some() || say.meaning.is_some() || say.note.is_some() || say.card_id.is_some() || !say.sources.is_empty();
        !has_more && say.lang.is_some() && say.points.len() <= MISSED_POINTS && say.points.iter().all(|point| !point.text.trim().is_empty())
    }

    /// A sentence to say, whole and checked.
    pub(super) fn say(&mut self, from: FromChecks<Say>) {
        let FromChecks { made_from, item: mut say } = from;
        // What our user asked for comes also when he wants no cards.
        let is_wanted = self.wants_help() || (say.purpose != Purpose::Reply && self.state.level == Level::Captions && self.state.state != Moment::After);
        if !is_wanted {
            self.counts.late += 1;
            return;
        }
        if !self.is_of_this_file(say.file_id.as_ref()) {
            return;
        }
        if say.purpose == Purpose::Missed {
            if self.missed(&mut say, &made_from) && !self.help.said.contains(&say.id) && !self.say_tells(&say, self.help.deal()) {
                self.show_say(say);
            } else {
                self.counts.old_text += 1;
            }
            return;
        }
        let ground = Ground::from(&say.why);
        let has_words = (say.text.is_some() || say.note.is_some()) && say.points.is_empty();
        // A sentence may stand on a page, a document or a call, never on one of our user's own rules (section 6.2).
        let on_sources = is_on_sources(&say);
        let is_there = if on_sources { self.is_settled(&say.why.line_id) } else { self.used(ground, say.purpose == Purpose::Reply).is_some() };
        let is_right = has_words && say.text.is_some() == say.lang.is_some() && is_there && !say.sources.iter().any(is_rule);
        // Our user reads it aloud as it is, so one word of its lines that is another one now is enough to drop it.
        let stands_on = |made: &&MadeFrom| !on_sources || grounds_of_words(&say).any(|ground| ground.line_id == made.line_id);
        let is_named = on_sources || made_from.iter().any(|made| made.line_id == say.why.line_id);
        let is_new = is_named && made_from.iter().filter(stands_on).all(|made| self.is_unchanged(made)) && !self.help.said.contains(&say.id);
        if !is_right || !is_new || !say.sources.iter().all(|proof| self.is_proof(proof)) || self.say_tells(&say, self.help.deal()) {
            self.counts.old_text += 1;
            return;
        }
        let Some(card_id) = &say.card_id else {
            self.show_say(say);
            return;
        };
        if self.help.card().is_some_and(|card| card.id == *card_id) {
            self.show_say(say);
        } else if self.help.waiting.iter().any(|waiting| waiting.card.id == *card_id) {
            self.help.says.retain(|other| other.card_id != say.card_id);
            self.help.says.push(say);
        } else {
            // Its card is gone already.
            self.counts.late += 1;
        }
    }

    fn show_say(&mut self, say: Say) {
        self.send("say.text", &say);
        self.help.said.insert(say.id.clone());
        let before = self.help.say.replace(say);
        self.help.answers.extend(before.filter(|say| say.purpose == Purpose::Answer));
    }

    pub(super) fn say_gone(&mut self, away: &Away) {
        self.help.says.retain(|say| say.id != away.id);
        if !self.close_say(&away.id, away.reason) && is_taken_back(away.reason) {
            self.take_back_answers(away.reason, |say| say.id == away.id);
        }
    }

    pub(super) fn close_say(&mut self, id: &str, reason: Reason) -> bool {
        let Some(say) = self.help.say.take_if(|say| say.id == id) else { return false };
        if say.purpose == Purpose::Answer && !is_taken_back(reason) {
            self.help.answers.push(say);
        }
        self.send("say.gone", &SayGone { id, reason });
        true
    }

    /// Takes earlier answers out of the side panel.
    fn take_back_answers(&mut self, reason: Reason, is_wrong: impl Fn(&Say) -> bool) {
        let (wrong, right): (Vec<Say>, Vec<Say>) = std::mem::take(&mut self.help.answers).into_iter().partition(is_wrong);
        self.help.answers = right;
        for say in wrong {
            self.send("say.gone", &SayGone { id: &say.id, reason });
        }
    }

    /// The sentence and every earlier answer that tells one of our user's rules goes, now that the rule is known.
    pub(super) fn take_back_what_tells(&mut self, deal: &Agreed) {
        if let Some(say) = self.help.sentence().filter(|say| self.say_tells(say, deal)) {
            // The side panel would keep an answer that has only expired.
            let reason = if say.purpose == Purpose::Answer { Reason::Wrong } else { Reason::Expired };
            let id = say.id.clone();
            self.close_say(&id, reason);
        }
        let told: Vec<String> = self.help.answers.iter().filter(|say| self.say_tells(say, deal)).map(|say| say.id.clone()).collect();
        self.take_back_answers(Reason::Wrong, |say| told.contains(&say.id));
    }

    // ---- the deal

    pub(super) fn agreed(&mut self, from: FromDeal) {
        let FromDeal { made_from, item: mut deal, keeps } = from;
        if !self.is_of_this_file(deal.file_id.as_ref()) {
            return;
        }
        // A version only grows: whoever sends a lower one does not know yet what both have said yes to.
        let is_older = |item: &AgreedItem| self.help.deal.items.iter().any(|known| known.id == item.id && item.version < known.version);
        if self.help.by_hand.is_some_and(|by_hand| by_hand.is_after(deal.state)) || deal.items.iter().any(is_older) {
            self.counts.late += 1;
            return;
        }
        self.keep_for_both(&mut deal);
        let proofs = || deal.items.iter().flat_map(|item| item.deal.iter().flat_map(|deal| &deal.proof).chain(item.offer.iter().flat_map(|offer| &offer.proof)));
        let grounds: Vec<Ground> = proofs().filter_map(in_this_call).collect();
        if !proofs().all(|proof| self.is_proof(proof)) || !self.is_about(&made_from, &grounds) {
            self.counts.old_text += 1;
            return;
        }
        if !keeps.is_empty() {
            self.keep_known(&mut deal, &keeps);
        }
        self.set_deal(deal);
    }

    /// Points that the relay names and does not know ([`FromDeal`]). Each stays as it is here, with what was said about it since.
    /// Its proofs were looked at when it came, and what lost one is gone.
    fn keep_known(&self, deal: &mut Agreed, keeps: &[String]) {
        let known = &self.help.deal;
        let mut new = std::mem::take(&mut deal.items);
        for old in &known.items {
            let is_kept = keeps.contains(&old.id);
            match new.iter().position(|item| item.id == old.id).map(|i| new.remove(i)) {
                Some(mut item) => {
                    if is_kept {
                        // The agreed value, said once more, is no new offer.
                        item.offer.take_if(|offer| offer.state == OfferState::Proposed && old.deal.as_ref().is_some_and(|deal| deal.value == offer.value));
                        item.deal.clone_from(&old.deal);
                    }
                    deal.items.push(item);
                }
                None if is_kept => {
                    let mut old = old.clone();
                    // A read back that the relay does not know has ended.
                    if let Some(offer) = &mut old.offer {
                        offer.state = OfferState::Proposed;
                    }
                    deal.items.push(old);
                }
                None => {}
            }
        }
        deal.items.append(&mut new);
        if matches!(deal.state, AgreedState::None | AgreedState::Draft | AgreedState::Agreed) {
            let is_open = deal.items.iter().any(|item| item.offer.is_some());
            let is_agreed = !is_open && deal.items.iter().any(|item| item.deal.is_some()) && [deal.state, known.state].contains(&AgreedState::Agreed);
            (deal.state, deal.agreed_at) = match () {
                () if is_agreed => (AgreedState::Agreed, deal.agreed_at.take().or_else(|| known.agreed_at.clone())),
                () if deal.items.is_empty() => (AgreedState::None, None),
                () => (AgreedState::Draft, None),
            };
        }
    }

    pub(super) fn set_deal(&mut self, deal: Agreed) {
        if deal == self.help.deal {
            return;
        }
        let is_agreed = deal.state == AgreedState::Agreed;
        if let Some(green) = self.help.card().filter(|card| card.check == 9 && !is_agreed).map(|card| card.id.clone()) {
            self.close_card(&green, Reason::FactChanged);
        }
        self.help.waiting.retain(|waiting| waiting.card.check != 9 || is_agreed);
        self.send("agreed.changed", &deal);
        self.help.deal = deal;
    }

    /// Our user heard their yes himself, which only counts while ear 2 cannot hear it. It is done here, so it works while the
    /// relay is away; the relay is told as well.
    pub(super) fn they_said_yes(&mut self) -> bool {
        if self.checks_now() == Checks::On || self.help.deal.state != AgreedState::WaitingThem {
            return false;
        }
        let at = self.wall();
        let mut deal = self.help.deal.clone();
        // Their yes covers what was read back. What was said later stays an offer.
        for item in &mut deal.items {
            if let Some(Offer { value, mut proof, .. }) = item.offer.take_if(|offer| offer.state != OfferState::Proposed) {
                proof.push(Proof::User { text: "Our user heard the other side say yes.".to_string(), at: at.clone(), said_by: Some(Side::Them) });
                item.deal = Some(Deal { value, proof });
                item.version += 1;
            }
        }
        let is_all = deal.items.iter().all(|item| item.offer.is_none()) && deal.items.iter().any(|item| item.deal.is_some());
        (deal.state, deal.agreed_at) = if is_all { (AgreedState::Agreed, Some(at)) } else { (AgreedState::Draft, None) };
        self.set_deal(deal);
        self.help.by_hand = Some(ByHand::TheySaidYes);
        true
    }

    /// Our user ends the read back, or does not wait for their yes any more.
    pub(super) fn stop_reading_back(&mut self) -> bool {
        if !matches!(self.help.deal.state, AgreedState::ReadingBack | AgreedState::WaitingThem | AgreedState::WaitingMe) {
            return false;
        }
        let mut deal = self.help.deal.clone();
        nothing_is_agreed(&mut deal);
        self.set_deal(deal);
        self.help.by_hand = Some(ByHand::Stopped);
        true
    }

    /// Our user starts a read back: what comes from now on belongs to it.
    pub(super) fn start_reading_back(&mut self) {
        self.help.by_hand = None;
    }

    // ---- before something changes

    /// A line gets another record: what stands on something that changes goes first.
    pub(super) fn take_back(&mut self, i: usize, next: &Line, by: Option<By>) {
        let before = self.lines[i].line.clone();
        let mut step = Step::new(&before, Some(next));
        step.changed.retain(|fact| !self.is_quiet(fact));
        if step.is_unsure || !step.changed.is_empty() || next.shown.text != before.shown.text {
            let is_answer = matches!(by, Some(By::Answer | By::Tap));
            self.take_back_for(&step, if is_answer { Reason::Answered } else { Reason::FactChanged });
        }
    }

    /// The line goes.
    pub(super) fn take_back_line(&mut self, i: usize) {
        let before = self.lines[i].line.clone();
        self.take_back_for(&Step::new(&before, None), Reason::LineGone);
    }

    /// Somebody heard a "not" or a yes in this line, or that nobody said one, and it cannot come into the record. The line looks as
    /// before, but nothing stands on it any more.
    pub(super) fn doubt_line(&mut self, i: usize) {
        let entry = &mut self.lines[i];
        if !std::mem::replace(&mut entry.is_unsure, true) && entry.phase == Phase::Settled {
            let before = entry.line.clone();
            self.take_back_for(&Step { is_unsure: true, ..Step::new(&before, Some(&before)) }, Reason::FactChanged);
        }
    }

    fn take_back_for(&mut self, step: &Step, reason: Reason) {
        self.help.waiting.retain(|waiting| !grounds_of(&waiting.card).into_iter().any(|ground| step.takes(ground)));
        self.help.says.retain(|say| !grounds_of_words(say).any(|ground| step.takes(ground)));
        if let Some(card) = self.help.card().filter(|card| grounds_of(card).into_iter().any(|ground| step.takes(ground))) {
            // Only a question is answered by the fact it asks about.
            let reason = if reason == Reason::Answered && card.check != 7 { Reason::FactChanged } else { reason };
            let id = card.id.clone();
            self.close_card(&id, reason);
        }
        // An answer is wrong when its price is another one now, also when it was our user who said so.
        let of_answer = if reason == Reason::Answered { Reason::FactChanged } else { reason };
        if let Some(say) = self.help.sentence().filter(|say| grounds_of_words(say).any(|ground| step.takes(ground)) || step.takes_points(say)) {
            let reason = if say.purpose == Purpose::Answer { of_answer } else { reason };
            let id = say.id.clone();
            self.close_say(&id, reason);
        }
        self.take_back_answers(of_answer, |say| grounds_of_words(say).any(|ground| step.takes(ground)));
        if let Some(deal) = self.deal_without(step) {
            self.set_deal(deal);
        }
    }

    /// The deal without every point and every yes that stands on something that changes. `None`: nothing of it does.
    fn deal_without(&self, step: &Step) -> Option<Agreed> {
        let takes = |proof: &Proof| in_this_call(proof).is_some_and(|ground| step.takes(ground));
        let is_yes = |proof: &Proof| in_this_call(proof).and_then(|ground| ground.fact_id).and_then(|id| step.before.facts.iter().find(|fact| fact.id == id)).is_some_and(|fact| fact.kind == "yesno");
        let mut deal = self.help.deal.clone();
        let mut is_other = false;
        for item in &mut deal.items {
            if item.deal.as_ref().is_some_and(|deal| deal.proof.iter().any(takes)) {
                item.deal = None;
                is_other = true;
            }
            if let Some(offer) = &mut item.offer {
                if offer.proof.iter().any(|proof| takes(proof) && !is_yes(proof)) {
                    item.offer = None;
                    is_other = true;
                } else if offer.proof.iter().any(takes) {
                    offer.proof.retain(|proof| !takes(proof));
                    is_other = true;
                }
            }
        }
        if !is_other {
            return None;
        }
        nothing_is_agreed(&mut deal);
        for item in &mut deal.items {
            if item.offer.as_ref().is_some_and(|offer| offer.proof.is_empty()) {
                item.offer = None;
            }
        }
        Some(deal)
    }

    /// Another person or project: what was made from the old file goes first.
    pub(super) fn forget_file(&mut self) {
        let old = self.state.file_id.clone();
        let is_old = |file: &Option<String>| file.is_some() && *file == old;
        self.help.waiting.retain(|waiting| !is_old(&waiting.card.file_id));
        self.help.says.retain(|say| !is_old(&say.file_id));
        if let Some(id) = self.help.card().filter(|card| is_old(&card.file_id)).map(|card| card.id.clone()) {
            self.close_card(&id, Reason::FileChanged);
        }
        if let Some(id) = self.help.sentence().filter(|say| is_old(&say.file_id)).map(|say| say.id.clone()) {
            self.close_say(&id, Reason::FileChanged);
        }
        self.take_back_answers(Reason::FileChanged, |say| is_old(&say.file_id));
        if is_old(&self.help.deal.file_id) {
            self.set_deal(Help::default().deal);
        }
    }

    /// No card and no sentence any more. `all`: also what our user asked for himself.
    pub(super) fn forget_help(&mut self, reason: Reason, all: bool) {
        self.help.forget_waiting();
        if let Some(id) = self.help.card().map(|card| card.id.clone()) {
            self.close_card(&id, reason);
        }
        if let Some(id) = self.help.sentence().filter(|say| all || say.purpose == Purpose::Reply).map(|say| say.id.clone()) {
            self.close_say(&id, reason);
        }
    }
}

#[cfg(test)]
pub(super) mod tests {
    use serde_json::{Value, json};

    use crate::keeper::places::units;
    use crate::keeper::testing::Call;
    use crate::output::Job;

    const RULE: &str = "Never below 4,300 riyals.";

    /// A call in which the other side said two prices, both clear.
    pub(in crate::keeper) fn call() -> Call {
        let mut call = Call::new();
        for (n, start, text, value, spoken) in [(1, 1_000, "It is 5,000 riyals.", 5_000, "5,000 riyals"), (2, 3_000, "Now it is 4,000 riyals.", 4_000, "4,000 riyals")] {
            let from = text.find(spoken).expect("the price");
            let place = json!([from, from + spoken.len()]);
            let reading = json!({"value": value, "unit": "SAR", "text": spoken, "ears": 2});
            let fact = json!({"id": format!("them-{n}/f1"), "kind": "amount", "value": value, "unit": "SAR", "state": "clear", "ears": 2, "tries": 0,
                "in_heard": place, "in_shown": place, "sound": [start, start + 900], "readings": [reading]});
            call.line(start, text, json!([fact]));
        }
        assert_eq!(call.newest("line.settled")["line"]["facts"][0]["state"], "clear");
        call
    }

    pub(in crate::keeper) fn quote(n: u64, start: u64, text: &str) -> Value {
        json!({"kind": "this_call", "line_id": format!("them-{n}"), "start_ms": start, "end_ms": start + 900, "said_by": "them", "quote": text, "quote_lang": "en"})
    }

    pub(in crate::keeper) fn rule() -> Value {
        json!({"kind": "rule", "rule_id": "u-1", "text": RULE})
    }

    /// A card about a changed price: it never waits.
    pub(in crate::keeper) fn price(call: &mut Call, at: u64) {
        let vars = json!({"agreed": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "now": {"kind": "amount", "value": 4_000, "unit": "SAR"}});
        let card = json!({"id": "card-1", "check": 1, "level": "amber", "title_key": "check.price_changed", "vars": vars,
            "proof": [quote(1, 1_000, "It is 5,000 riyals.")], "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        call.put(at, "card", json!({"made_from": [], "item": card}));
    }

    /// A card about our user's lowest price: it waits while the other one is open. `limit`: as a number, not only in the text.
    pub(in crate::keeper) fn private(call: &mut Call, at: u64, limit: bool) {
        let mut vars = json!({"op": "at_least", "now": {"kind": "amount", "value": 4_000, "unit": "SAR"}});
        if limit {
            vars["limit"] = json!({"kind": "amount", "value": 4_300, "unit": "SAR"});
        }
        let card = json!({"id": "card-2", "check": 6, "level": "amber", "title_key": "check.your_rule", "vars": vars, "proof": [rule()],
            "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        call.put(at, "card", json!({"made_from": [], "item": card}));
    }

    pub(in crate::keeper) fn say(call: &mut Call, at: u64, id: &str, more: Value) {
        let mut say = json!({"id": id, "purpose": "reply", "lang": "en", "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        say.as_object_mut().expect("an object").extend(more.as_object().expect("an object").clone());
        let line_of = |message: &Value| Some(&message["data"]["line"]).filter(|line| line["id"] == say["why"]["line_id"]).map(|line| line["shown"]["text"].clone());
        // A line that is not there has no words.
        let text = call.sent.iter().rev().find_map(line_of).unwrap_or(json!(""));
        let made_from = json!([{"line_id": say["why"]["line_id"], "text": text}]);
        call.put(at, "say", json!({"made_from": made_from, "item": say}));
    }

    /// Whoever wrote the sentence says which words its line had. Without them nobody can see that they are others now.
    #[test]
    fn a_sentence_names_the_words_of_the_line_it_stands_on() {
        let (first, second) = (json!({"line_id": "them-1", "text": "It is 5,000 riyals."}), json!({"line_id": "them-2", "text": "Now it is 4,000 riyals."}));
        let old = json!({"line_id": "them-2", "text": "Now it is 40,000 riyals."});
        let rows = [(json!([]), false), (json!([first]), false), (json!([first, old]), false), (json!([second]), true), (json!([first, second]), true)];
        for (k, (made_from, is_right)) in rows.into_iter().enumerate() {
            let mut call = call();
            let say = json!({"id": "say-1", "purpose": "reply", "lang": "en", "text": "Is that for all of it?", "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
            call.put(6_000, "say", json!({"made_from": made_from, "item": say}));
            assert_eq!(call.kinds(0).contains(&"say.text"), is_right, "row {k}");
            assert_eq!(call.keeper.counts().old_text, u64::from(!is_right), "row {k}");
        }
    }

    #[test]
    fn a_sentence_that_waits_with_its_card_never_tells_the_rule() {
        for limit in [true, false] {
            let mut call = call();
            price(&mut call, 6_000);
            private(&mut call, 6_100, limit);
            say(&mut call, 6_200, "say-1", json!({"text": "I cannot go below 4,300 riyals.", "card_id": "card-2"}));
            call.until(40_000);
            assert_eq!(call.newest("check.card")["card"]["id"], "card-2", "the private card came at last");
            assert!(!call.kinds(0).contains(&"say.text"), "limit {limit}");
            assert_eq!(call.keeper.counts().old_text, 1);
        }
    }

    #[test]
    fn a_number_from_the_rule_may_be_said_when_it_was_said_in_the_call() {
        let mut call = call();
        private(&mut call, 6_000, true);
        say(&mut call, 6_200, "say-1", json!({"text": "You said 4,000 riyals.", "card_id": "card-2"}));
        assert_eq!(call.newest("say.text")["id"], "say-1");
    }

    #[test]
    fn an_open_sentence_goes_when_it_turns_out_to_tell_a_rule() {
        let mut call = call();
        say(&mut call, 6_000, "say-1", json!({"text": "Can we do 4,300 riyals?"}));
        assert_eq!(call.newest("say.text")["id"], "say-1");
        price(&mut call, 6_100);
        let before = call.sent.len();
        private(&mut call, 6_200, false);
        assert_eq!(call.kinds(before), ["say.gone"]);
        assert_eq!(*call.newest("say.gone"), json!({"id": "say-1", "reason": "expired"}));
    }

    #[test]
    fn a_waiting_sentence_goes_when_another_card_brings_the_rule() {
        let mut call = call();
        price(&mut call, 6_000);
        let card = json!({"id": "card-3", "check": 3, "level": "amber", "title_key": "check.extra_work", "proof": [quote(1, 1_000, "It is 5,000 riyals.")],
            "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        call.put(6_050, "card", json!({"made_from": [], "item": card}));
        say(&mut call, 6_100, "say-1", json!({"text": "Can we do 4,300 riyals?", "card_id": "card-3"}));
        private(&mut call, 6_200, false);
        call.until(60_000);
        assert!(!call.kinds(0).contains(&"say.text"));
    }

    #[test]
    fn a_card_that_is_not_taken_tells_its_rule_too() {
        // Its line is not there, it belongs to another person, or a word in it is of a later version.
        for (field, value) in [("why", json!({"line_id": "them-9"})), ("file_id", json!("p_2")), ("level", json!("purple"))] {
            let mut call = call();
            let topic = json!({"id": "t-1", "names": {"en": "Price", "ar": "السعر", "ur": "قیمت"}});
            let deal = json!({"value": {"kind": "amount", "value": 4_300, "unit": "SAR"}, "proof": [quote(2, 3_000, "Now it is 4,000 riyals.")]});
            call.put(5_900, "agreed", json!({"made_from": [], "item": {"state": "draft", "items": [{"id": "ag-1", "version": 1, "topic": topic, "deal": deal}]}}));
            let mut card = json!({"id": "card-2", "check": 6, "level": "amber", "title_key": "check.your_rule", "proof": [rule()], "why": {"line_id": "them-2"}});
            card[field] = value;
            let before = call.sent.len();
            call.put(6_000, "card", json!({"made_from": [], "item": card}));
            say(&mut call, 6_200, "say-1", json!({"text": "I cannot go below 4,300 riyals."}));
            assert_eq!(call.kinds(before), ["agreed.changed"], "{field}");
            assert_eq!(call.newest("agreed.changed")["items"], json!([]), "{field}");
        }
    }

    #[test]
    fn a_card_that_tells_a_limit_is_private_as_soon_as_the_rule_is_known() {
        let paper = json!({"kind": "document", "file_id": "d-1", "name": "Offer", "quote": "All of it for 4,300 riyals.", "quote_lang": "en"});
        let theirs = json!({"kind": "voice_note", "recording_id": "r_1", "start_ms": 1_000, "end_ms": 2_000, "said_by": "them", "quote": "All of it for 4,300 riyals.", "quote_lang": "en",
            "at": "2026-12-01T15:12:00+03:00", "playable": true});
        for (proof, is_secret) in [(quote(1, 1_000, "It is 5,000 riyals."), true), (paper, true), (theirs, false)] {
            // The rule is known before the card comes, or only after it.
            for is_first in [true, false] {
                let mut call = call();
                let vars = json!({"own_price": {"kind": "amount", "value": 4_300, "unit": "SAR"}});
                let card = json!({"id": "card-1", "check": 3, "level": "amber", "title_key": "check.extra_work", "vars": vars, "proof": [proof],
                    "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
                let card = json!({"made_from": [], "item": card});
                if !is_first {
                    call.put(6_000, "card", card.clone());
                }
                let before = call.web.len();
                private(&mut call, 6_100, true);
                if is_first {
                    call.put(6_200, "card", card);
                }
                // The two cards come one after the other.
                call.until(26_150);
                let shown = call.sent.iter().rev().map(|message| &message["data"]["card"]).find(|card| card["id"] == "card-1").expect("the card");
                assert_eq!(shown.get("private").is_some(), is_secret, "the rule first: {is_first}");
                assert_eq!(call.web[before..].iter().any(|message| message.contains("4300")), !is_secret && is_first, "the rule first: {is_first}");
            }
        }
    }

    #[test]
    fn no_sentence_and_no_deal_stands_on_a_rule() {
        let mut call = call();
        say(&mut call, 6_000, "say-1", json!({"text": "That is too low.", "sources": [rule()]}));
        assert!(!call.kinds(0).contains(&"say.text"));

        let value = json!({"kind": "amount", "value": 4_000, "unit": "SAR"});
        let offer = |proof: Value| json!({"value": value, "by": "them", "state": "proposed", "proof": proof});
        let topic = |k: u64| json!({"id": format!("t-{k}"), "names": {"en": "Point", "ar": "نقطة", "ur": "نکتہ"}});
        let items = json!([
            {"id": "ag-1", "version": 1, "topic": topic(1), "offer": offer(json!([rule(), quote(2, 3_000, "Now it is 4,000 riyals.")]))},
            {"id": "ag-2", "version": 1, "topic": topic(2), "offer": offer(json!([]))},
            {"id": "ag-3", "version": 1, "topic": topic(3), "deal": {"value": value, "proof": [rule()]}, "offer": offer(json!([quote(2, 3_000, "Now it is 4,000 riyals.")]))},
            {"id": "ag-4", "version": 0, "topic": topic(4)},
        ]);
        call.put(6_100, "agreed", json!({"made_from": [], "item": {"state": "draft", "items": items}}));
        let deal = call.newest("agreed.changed");
        let ids: Vec<&str> = deal["items"].as_array().expect("items").iter().filter_map(|item| item["id"].as_str()).collect();
        assert_eq!(ids, ["ag-3", "ag-4"], "a value with a rule behind it, or with nothing, is not taken");
        assert!(deal["items"][0].get("deal").is_none());
        let all = call.sent.iter().map(Value::to_string).chain(call.web.iter().cloned());
        assert!(all.into_iter().all(|message| !message.contains(RULE)));
    }

    #[test]
    fn a_limit_of_our_user_never_stands_in_the_deal() {
        let value = |number: u64| json!({"kind": "amount", "value": number, "unit": "SAR"});
        let said = |text: &str| json!([quote(2, 3_000, text)]);
        let before = |text: &str| json!([{"kind": "call", "recording_id": "r_1", "start_ms": 1_000, "end_ms": 2_000, "said_by": "them", "quote": text, "quote_lang": "en",
            "at": "2026-12-01T15:12:00+03:00", "playable": true}]);
        let note = json!([{"kind": "user", "text": RULE, "at": "2026-12-01T15:12:00+03:00"}]);
        // The value, what proves it, and whether both sides may see it once the rule is known.
        let all = [
            (value(4_300), said("Now it is 4,000 riyals."), false),
            (value(4_000), said("Now it is 4,000 riyals."), true),
            (value(4_300), before("4,300 riyals is fine."), true),
            (value(4_300), before("We talked about the price."), false),
            (value(4_000), note, false),
        ];
        for (k, (value, proof, is_shown)) in all.into_iter().enumerate() {
            let topic = json!({"id": "t-1", "names": {"en": "Price", "ar": "السعر", "ur": "قیمت"}});
            let item = json!({"id": "ag-1", "version": 1, "topic": topic, "deal": {"value": value, "proof": proof}});
            let deal = json!({"made_from": [], "item": {"state": "agreed", "agreed_at": "2026-12-22T11:00:00+03:00", "items": [item]}});
            // The rule is known before the deal comes, or only after it.
            for is_first in [true, false] {
                let mut call = call();
                let points = |message: &Value| message["data"]["items"].as_array().map_or(0, Vec::len);
                let shown = |call: &Call| call.sent.iter().rev().find(|message| message["type"] == "agreed.changed").map_or(0, points);
                if is_first {
                    private(&mut call, 6_000, true);
                }
                call.put(6_100, "agreed", deal.clone());
                if !is_first {
                    assert_eq!(shown(&call), 1, "{k}: nobody knows the rule yet");
                    private(&mut call, 6_200, true);
                }
                assert_eq!(shown(&call), usize::from(is_shown), "{k}, the rule first: {is_first}");
                let was_ever_shown = call.sent.iter().any(|message| message["type"] == "agreed.changed" && points(message) > 0);
                assert_eq!(was_ever_shown, is_shown || !is_first, "{k}");
            }
        }
    }

    pub(in crate::keeper) fn command(call: &mut Call, at: u64, name: &str, data: Value) {
        let id = format!("k-{at}-{name}-{data}");
        call.put(at, "command", json!({"command": name, "command_id": id, "call": "c_1", "data": data}));
    }

    /// The commands that others got.
    pub(in crate::keeper) fn handed_on(call: &Call) -> Vec<String> {
        let name = |job: &Job| match job {
            Job::Command(command) => Some(command.command.clone()),
            _ => None,
        };
        call.jobs.iter().filter_map(name).collect()
    }

    /// Two prices were read back, and our user has read them aloud; a third one was said after that.
    fn waiting(call: &mut Call, at: u64, state: &str) {
        let offer = |state: &str| {
            json!({"value": {"kind": "amount", "value": 4_000, "unit": "SAR"}, "by": "them", "state": state, "proof": [quote(2, 3_000, "Now it is 4,000 riyals.")]})
        };
        let item = |k: u64, state: &str| json!({"id": format!("ag-{k}"), "version": 1, "topic": {"id": format!("t-{k}"), "names": {"en": "Point", "ar": "نقطة", "ur": "نکتہ"}}, "offer": offer(state)});
        call.put(at, "agreed", json!({"made_from": [], "item": {"state": state, "items": [item(1, "yes_me"), item(2, "yes_me")]}}));
    }

    #[test]
    fn a_yes_by_hand_counts_only_while_ear_2_cannot_hear_it() {
        let mut call = call();
        waiting(&mut call, 6_000, "waiting_them");
        let before = call.sent.len();
        command(&mut call, 6_100, "agreed.they_said_yes", json!({}));
        assert_eq!((call.kinds(before), handed_on(&call)), (vec![], vec![]), "ear 2 is there and hears the yes itself");

        call.put(6_200, "relay", json!("away"));
        command(&mut call, 6_300, "agreed.they_said_yes", json!({}));
        let deal = call.newest("agreed.changed");
        assert_eq!((&deal["state"], &deal["agreed_at"]), (&json!("agreed"), &json!("2026-12-22T11:00:06.300+03:00")));
        for item in deal["items"].as_array().expect("items") {
            assert_eq!((&item["version"], item.get("offer")), (&json!(2), None));
            let proof = item["deal"]["proof"].as_array().expect("a proof");
            assert_eq!((&proof[0]["kind"], &proof[1]["kind"], &proof[1]["said_by"]), (&json!("this_call"), &json!("user"), &json!("them")));
            assert!(proof[1].get("quote").is_none(), "nobody shows it as their words");
        }
        assert_eq!(handed_on(&call), ["agreed.they_said_yes"], "the relay is told when it is back");
        let before = call.sent.len();
        command(&mut call, 6_400, "agreed.they_said_yes", json!({}));
        assert_eq!(call.kinds(before), [""; 0], "it is agreed already");
    }

    #[test]
    fn a_yes_by_hand_covers_only_what_was_read_back() {
        let mut call = call();
        waiting(&mut call, 6_000, "waiting_them");
        let mut deal = call.newest("agreed.changed").clone();
        deal["items"][1]["offer"]["state"] = json!("proposed");
        call.put(6_050, "agreed", json!({"made_from": [], "item": deal}));
        call.put(6_100, "relay", json!("away"));
        command(&mut call, 6_300, "agreed.they_said_yes", json!({}));
        let deal = call.newest("agreed.changed");
        assert_eq!((&deal["state"], deal.get("agreed_at")), (&json!("draft"), None), "nothing is agreed while an offer is open");
        assert!(deal["items"][0].get("offer").is_none() && deal["items"][0].get("deal").is_some());
        assert!(deal["items"][1].get("deal").is_none());
        assert_eq!(deal["items"][1]["offer"]["state"], "proposed");
    }

    /// A point as a relay sends it: the offer and the deal are said by them at 4,000 riyals.
    fn point(k: u64, version: u64, more: &[(&str, u64)]) -> Value {
        let mut item = json!({"id": format!("ag-{k}"), "version": version, "topic": {"id": format!("t-{k}"), "names": {"en": "Point", "ar": "نقطة", "ur": "نکتہ"}}});
        for (name, value) in more {
            let value = json!({"kind": "amount", "value": value, "unit": "SAR"});
            item[*name] = json!({"value": value, "proof": [quote(2, 3_000, "Now it is 4,000 riyals.")]});
            if *name == "offer" {
                item[*name]["by"] = json!("them");
                item[*name]["state"] = json!("proposed");
            }
        }
        item
    }

    /// Both sides agreed on two points. Then another relay goes on, which knows only that there are two.
    fn agreed_before() -> Call {
        let mut call = call();
        let items = [point(1, 2, &[("deal", 4_000)]), point(2, 1, &[("deal", 4_000)])];
        call.put(6_000, "agreed", json!({"made_from": [], "item": {"state": "agreed", "agreed_at": "2026-12-22T11:00:06+03:00", "items": items}}));
        assert_eq!(call.newest("agreed.changed")["items"].as_array().map(Vec::len), Some(2));
        call
    }

    fn from_another_relay(call: &mut Call, at: u64, state: &str, items: &[Value], keeps: &[&str]) {
        call.put(at, "agreed", json!({"made_from": [], "item": {"state": state, "items": items}, "keeps": keeps}));
    }

    #[test]
    fn a_relay_that_begins_in_the_call_takes_nothing_away_that_it_does_not_know() {
        let mut call = agreed_before();
        let before = call.newest("agreed.changed").clone();
        let sent = call.sent.len();
        from_another_relay(&mut call, 6_100, "none", &[], &["ag-1", "ag-2"]);
        assert_eq!(call.kinds(sent), [""; 0], "nothing changed for our user");

        // A new offer stands beside what is agreed. The same value once more is none.
        from_another_relay(&mut call, 6_200, "draft", &[point(1, 2, &[("offer", 4_000)])], &["ag-1", "ag-2"]);
        assert_eq!(call.kinds(sent), [""; 0], "that is what is agreed");
        from_another_relay(&mut call, 6_300, "draft", &[point(1, 2, &[("offer", 4_100)])], &["ag-1", "ag-2"]);
        let deal = call.newest("agreed.changed").clone();
        assert_eq!((&deal["state"], deal.get("agreed_at")), (&json!("draft"), None));
        assert_eq!((&deal["items"][0]["deal"], &deal["items"][0]["offer"]["value"]["value"]), (&before["items"][0]["deal"], &json!(4_100)));
        assert_eq!(deal["items"][1], before["items"][1]);

        // Both say yes to it, so the point is of the new relay from then on.
        call.put(
            6_400,
            "agreed",
            json!({"made_from": [], "item": {"state": "agreed", "agreed_at": "2026-12-22T11:00:06.400+03:00", "items": [point(1, 3, &[("deal", 4_100)])]}, "keeps": ["ag-2"]}),
        );
        let deal = call.newest("agreed.changed").clone();
        assert_eq!((&deal["state"], &deal["agreed_at"]), (&json!("agreed"), &json!("2026-12-22T11:00:06.400+03:00")));
        assert_eq!((&deal["items"][0]["version"], &deal["items"][0]["deal"]["value"]["value"]), (&json!(3), &json!(4_100)));
        assert_eq!(deal["items"][1], before["items"][1]);

        // Our user takes the other one out: the relay names it no more.
        from_another_relay(&mut call, 6_500, "agreed", &[point(1, 3, &[("deal", 4_100)])], &[]);
        assert_eq!(call.newest("agreed.changed")["items"].as_array().map(Vec::len), Some(1));
    }

    #[test]
    fn a_relay_that_names_a_point_makes_no_deal_of_it() {
        // Nothing was agreed before: names alone are nothing.
        let mut call = call();
        let sent = call.sent.len();
        from_another_relay(&mut call, 6_000, "none", &[], &["ag-1", "ag-9"]);
        assert_eq!(call.kinds(sent), [""; 0]);
        from_another_relay(&mut call, 6_100, "draft", &[point(1, 1, &[("offer", 4_000)])], &["ag-1", "ag-9"]);
        let deal = call.newest("agreed.changed").clone();
        assert_eq!((&deal["state"], deal["items"].as_array().map(Vec::len)), (&json!("draft"), Some(1)));
        assert!(deal["items"][0].get("deal").is_none());

        // A deal that such a relay sends for a point it does not know is not taken either.
        let mut call = agreed_before();
        let before = call.newest("agreed.changed").clone();
        let sent = call.sent.len();
        from_another_relay(&mut call, 6_100, "agreed", &[point(1, 2, &[("deal", 4_300)])], &["ag-1", "ag-2"]);
        assert_eq!(call.kinds(sent), [""; 0]);
        assert_eq!(call.newest("agreed.changed"), &before);
    }

    #[test]
    fn a_read_back_can_be_stopped() {
        for state in ["reading_back", "waiting_them"] {
            let mut call = call();
            waiting(&mut call, 6_000, state);
            command(&mut call, 6_100, "agreed.stop", json!({}));
            let deal = call.newest("agreed.changed");
            assert_eq!(deal["state"], "draft");
            assert!(deal["items"].as_array().expect("items").iter().all(|item| item["offer"]["state"] == "proposed" && item.get("deal").is_none()));
            let before = call.sent.len();
            command(&mut call, 6_200, "agreed.stop", json!({}));
            assert_eq!((call.kinds(before), handed_on(&call)), (vec![], vec!["agreed.stop".to_string()]), "once");
        }
    }

    #[test]
    fn what_the_relay_made_before_a_stop_or_a_yes_by_hand_comes_too_late() {
        for by_hand in ["agreed.stop", "agreed.they_said_yes"] {
            let mut call = call();
            waiting(&mut call, 6_000, "waiting_them");
            call.put(6_050, "relay", json!("away"));
            command(&mut call, 6_100, by_hand, json!({}));
            let deal = call.newest("agreed.changed").clone();
            call.put(6_150, "relay", json!("on"));
            let before = call.sent.len();
            waiting(&mut call, 6_200, "waiting_them");
            waiting(&mut call, 6_210, "reading_back");
            assert!(!call.kinds(before).contains(&"agreed.changed"), "{by_hand}");
            assert_eq!(call.newest("agreed.changed"), &deal);

            // So does an offer that knows nothing of the yes: the deal would be gone.
            let is_yes = by_hand == "agreed.they_said_yes";
            waiting(&mut call, 6_250, "draft");
            assert_eq!(call.newest("agreed.changed") == &deal, is_yes, "{by_hand}");

            // A new offer is news, and so is another read back.
            let mut news = deal.clone();
            news["state"] = json!("draft");
            news.as_object_mut().expect("a deal").remove("agreed_at");
            news["items"][0]["offer"] = json!({"value": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "by": "them", "state": "proposed", "proof": [quote(1, 1_000, "It is 5,000 riyals.")]});
            call.put(6_300, "agreed", json!({"made_from": [], "item": news}));
            assert_eq!(call.newest("agreed.changed")["items"][0]["offer"]["value"]["value"], 5_000, "{by_hand}");
            if is_yes {
                continue;
            }
            command(&mut call, 6_400, "agreed.read_back", json!({}));
            waiting(&mut call, 6_500, "reading_back");
            assert_eq!(call.newest("agreed.changed")["state"], "reading_back");
        }
    }

    #[test]
    fn another_day_is_taken_only_when_it_is_on_the_card_and_good_for_both() {
        let mut call = call();
        let days: Vec<Value> = (11..18).map(|day| json!({"date": format!("2027-01-{day}"), "off": day >= 15})).collect();
        let vars = json!({"date": "2027-01-15", "country": "SA", "reason": "holiday", "expected": true, "better": "2027-01-14", "days": days});
        let calendar = json!({"kind": "calendar", "country": "SA", "date": "2027-01-15", "source": "https://example.org"});
        let card = json!({"id": "card-4", "check": 4, "level": "amber", "title_key": "check.day_off", "vars": vars, "proof": [calendar], "why": {"line_id": "them-2"}});
        call.put(6_000, "card", json!({"made_from": [], "item": card}));
        assert_eq!(call.newest("check.card")["card"]["vars"]["expected"], true);
        for (card, date) in [("card-4", "2027-01-16"), ("card-4", "2027-01-20"), ("card-4", ""), ("card-1", "2027-01-13")] {
            command(&mut call, 6_100, "card.day", json!({"card_id": card, "date": date}));
        }
        assert!(handed_on(&call).is_empty());
        command(&mut call, 6_200, "card.day", json!({"card_id": "card-4", "date": "2027-01-13"}));
        assert_eq!(handed_on(&call), ["card.day"]);
    }

    fn missed(call: &mut Call, at: u64, id: &str, points: &[(&str, &str)]) {
        missed_with(call, at, id, points, json!({}));
    }

    fn missed_with(call: &mut Call, at: u64, id: &str, points: &[(&str, &str)], more: Value) {
        let points: Vec<Value> = points.iter().map(|(line, text)| json!({"line_id": line, "text": text})).collect();
        let mut say = json!({"id": id, "purpose": "missed", "lang": "en", "points": points, "why": {"line_id": "them-1"}});
        say.as_object_mut().expect("an object").extend(more.as_object().expect("an object").clone());
        let made_from = json!([{"line_id": "them-1", "text": "It is 5,000 riyals."}, {"line_id": "them-2", "text": "Now it is 4,000 riyals."}]);
        call.put(at, "say", json!({"made_from": made_from, "item": say}));
    }

    #[test]
    fn what_was_missed_carries_nothing_but_its_points() {
        let mut call = call();
        let more = [
            json!({"sources": [rule()]}),
            json!({"sources": [quote(1, 1_000, "It is 5,000 riyals.")]}),
            json!({"text": "They said 4,000 riyals."}),
            json!({"note": {"lang": "en", "text": "James agrees."}}),
            json!({"meaning": {"lang": "ar", "text": "نعم"}}),
            json!({"card_id": "card-1"}),
            json!({"lang": null}),
        ];
        for (k, more) in more.into_iter().enumerate() {
            missed_with(&mut call, 6_000, &format!("say-{k}"), &[("them-2", "The price is 4,000 riyals now.")], more);
        }
        assert!(!call.kinds(0).contains(&"say.text"));
        // And the points only stand in a sentence of their own.
        say(&mut call, 6_100, "say-9", json!({"text": "That is fine.", "points": [{"line_id": "them-2", "text": "The price is 4,000 riyals now."}]}));
        assert!(!call.kinds(0).contains(&"say.text"));
        assert!(call.sent.iter().map(Value::to_string).all(|message| !message.contains(RULE)));
    }

    #[test]
    fn what_was_missed_holds_only_lines_of_the_last_minute_and_goes_when_one_is_doubted() {
        let mut call = call();
        command(&mut call, 6_000, "say.missed", json!({}));
        assert_eq!(handed_on(&call), ["say.missed"]);
        // Line 1 ended at 2 s, line 2 at 4 s.
        missed(&mut call, 63_000, "say-1", &[("them-2", "The price is 4,000 riyals now."), ("them-1", "The price was 5,000 riyals."), ("them-9", "Nobody said this.")]);
        let say = call.newest("say.text");
        assert_eq!(say["points"], json!([{"line_id": "them-2", "text": "The price is 4,000 riyals now."}]));
        assert_eq!((&say["why"], say.get("text"), say.get("note")), (&json!({"line_id": "them-2"}), None, None));

        let before = call.sent.len();
        command(&mut call, 63_500, "line.listen_again", json!({"line_id": "them-2", "at": [10, 22]}));
        assert_eq!(call.kinds(before), ["say.gone", "fact.checking"]);

        call.until(70_000);
        let before = call.sent.len();
        missed(&mut call, 70_000, "say-2", &[("them-1", "The price was 5,000 riyals.")]);
        assert_eq!(call.kinds(before), [""; 0], "without a point nothing comes");
    }

    #[test]
    fn what_was_missed_stands_in_the_order_it_was_said_and_never_tells_a_rule() {
        let mut call = call();
        let points = [("them-2", "The price is 4,000 riyals now."), ("them-1", "The price was 5,000 riyals.")];
        missed(&mut call, 6_000, "say-1", &points);
        assert_eq!(call.newest("say.text")["points"][0]["line_id"], "them-1");
        assert_eq!(call.newest("say.text")["why"]["line_id"], "them-2");
        price(&mut call, 6_100);
        private(&mut call, 6_200, true);
        let before = call.sent.len();
        missed(&mut call, 6_300, "say-2", &[("them-2", "4,000 riyals, which is under your 4,300.")]);
        missed(&mut call, 6_400, "say-3", &[("them-2", "1"), ("them-2", "2"), ("them-2", "3"), ("them-1", "4")]);
        assert_eq!(call.kinds(before), [""; 0]);
    }

    #[test]
    fn a_question_or_a_changed_price_keeps_no_other_card_away() {
        // The other card comes one second after the first one has left.
        for (check, title, comes) in [(1, "check.price_changed", true), (3, "check.extra_work", false)] {
            let mut call = call();
            let first = json!({"id": "card-1", "check": check, "level": "amber", "title_key": title, "proof": [quote(1, 1_000, "It is 5,000 riyals.")],
                "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
            call.put(6_000, "card", json!({"made_from": [], "item": first}));
            command(&mut call, 8_000, "card.close", json!({"card_id": "card-1"}));
            private(&mut call, 9_000, false);
            assert_eq!(call.newest("check.card")["card"]["id"] == "card-2", comes, "check {check}");
            call.until(26_500);
            assert_eq!(call.newest("check.card")["card"]["id"], "card-2", "it comes when its time has come");
        }
    }

    #[test]
    fn an_answer_goes_when_what_it_quotes_from_this_call_changes() {
        for (round, is_other) in [(None, false), (Some(2), true)] {
            let mut call = call();
            // Our user asked about the first price; the answer stands on the second line too.
            let more = json!({"purpose": "answer", "text": "It is 4,000 riyals now.", "why": {"line_id": "them-1"}, "sources": [quote(2, 3_000, "Now it is 4,000 riyals.")]});
            say(&mut call, 6_000, "say-1", more);
            assert_eq!(call.newest("say.text")["id"], "say-1");
            let before = call.sent.len();
            if let Some(n) = round {
                command(&mut call, 7_000, "line.listen_again", json!({"line_id": format!("them-{n}"), "at": [10, 15]}));
            }
            let kinds = call.kinds(before);
            assert_eq!(kinds.contains(&"say.gone"), is_other, "{kinds:?}");
            if is_other {
                assert_eq!(call.newest("say.gone")["reason"], "fact_changed");
                assert!(kinds.iter().position(|kind| *kind == "say.gone") < kinds.iter().position(|kind| *kind == "fact.checking"), "it goes first: {kinds:?}");
            }
        }
    }

    /// An answer about the second price, asked for with the command `k-1`.
    fn answer(call: &mut Call, at: u64, more: Value) {
        let mut answer = json!({"purpose": "answer", "text": "It is 4,000 riyals now. You can go to 4,300.", "command_id": "k-1", "file_id": "p_1"});
        answer.as_object_mut().expect("an object").extend(more.as_object().expect("an object").clone());
        say(call, at, "say-1", answer);
        assert_eq!((came(call, "say.text", "say-1"), &call.newest("say.text")["command_id"]), (1, &json!("k-1")), "it says what it answers");
    }

    /// The side panel shows an answer also when it has left the strip (section 6.2). Whoever changes what it stands on takes it back
    /// there, and before the change is told.
    #[test]
    fn an_earlier_answer_is_taken_back_when_it_is_not_right_any_more() {
        type Act = fn(&mut Call, u64);
        let leaves: [(&str, Act); 3] = [
            ("our user closed it", |call, at| command(call, at, "say.close", json!({"id": "say-1"}))),
            ("its time was over", |call, at| call.put(at, "say_gone", json!({"id": "say-1", "reason": "expired"}))),
            ("another sentence came", |call, at| say(call, at, "say-2", json!({"text": "Is that for all of it?", "why": {"line_id": "them-1"}}))),
        ];
        fn rule(call: &mut Call, at: u64, text: &str) {
            let rule = json!({"kind": "rule", "rule_id": "u-2", "text": text});
            let card = json!({"id": "card-9", "check": 6, "level": "amber", "title_key": "check.your_rule", "proof": [rule], "why": {"line_id": "them-1", "fact_id": "them-1/f1"}});
            call.put(at, "card", json!({"made_from": [], "item": card}));
        }
        // Somebody hears "Not now" where the line says "Now". The price itself stays as it was.
        fn not_now(call: &mut Call, at: u64) {
            let not = json!({"id": "", "kind": "not", "value": null, "state": "checking", "ears": 1, "tries": 0, "in_heard": [0, 3], "in_shown": [0, 3], "sound": [3_000, 3_300],
                "readings": [{"value": null, "text": "Now", "ears": 1}, {"value": "not", "text": "Not now", "ears": 1}]});
            call.put(at, "fact", json!({"line_id": "them-2", "made_from": "Now it is 4,000 riyals.", "round": 1, "by": "listen_again", "fact": not}));
        }
        let after: [(&str, Act, Option<&str>); 10] = [
            ("a \"not\" is heard in its line", not_now, Some("fact_changed")),
            ("a \"not\" is heard in its line, too late for the record", |call, at| not_now(call, at + 2_500), Some("fact_changed")),
            ("its price is heard again", |call, at| command(call, at, "line.listen_again", json!({"line_id": "them-2", "at": [10, 22]})), Some("fact_changed")),
            ("another price is heard again", |call, at| command(call, at, "line.listen_again", json!({"line_id": "them-1", "at": [6, 18]})), None),
            ("its line goes", |call, at| call.put(at, "gone", json!({"side": "them", "ear_line": 3_000, "reason": "echo"})), Some("line_gone")),
            ("another customer", |call, at| command(call, at, "file.pick", json!({"file_id": "p_2"})), Some("file_changed")),
            ("it was wrong", |call, at| call.put(at, "say_gone", json!({"id": "say-1", "reason": "wrong"})), Some("wrong")),
            ("it has left already", |call, at| call.put(at, "say_gone", json!({"id": "say-1", "reason": "expired"})), None),
            ("it turns out to tell a rule", |call, at| rule(call, at, "Never above 4,300 riyals."), Some("wrong")),
            ("a rule comes with a price that both heard", |call, at| rule(call, at, "Never above 4,000 riyals."), None),
        ];
        for (left, leave) in leaves {
            for (what, change, reason) in &after {
                let mut call = call();
                answer(&mut call, 6_000, json!({}));
                leave(&mut call, 7_000);
                assert!(call.keeper.help.sentence().is_none_or(|say| say.id != "say-1"), "{left}");
                let before = call.sent.len();
                change(&mut call, 9_000);
                let of_it = |message: &&Value| message["type"] == "say.gone" && message["data"]["id"] == "say-1";
                let gone: Vec<&str> = call.sent[before..].iter().filter(of_it).filter_map(|message| message["data"]["reason"].as_str()).collect();
                assert_eq!(gone, Vec::from_iter(*reason), "{left}, then {what}");
                let of_line = call.kinds(before).iter().position(|kind| kind.starts_with("fact.") || *kind == "line.gone");
                let of_answer = call.sent[before..].iter().position(|message| of_it(&message));
                assert!(of_line.is_none() || of_answer.is_none() || of_answer < of_line, "{left}, then {what}: it goes first");
                // It is taken back once.
                let before = call.sent.len();
                call.put(12_000, "say_gone", json!({"id": "say-1", "reason": "wrong"}));
                assert_eq!(call.sent[before..].iter().filter(of_it).count(), usize::from(reason.is_none()), "{left}, then {what}, then it was wrong");
            }
        }
    }

    /// An answer in the strip that a change makes wrong says so, and not only that it leaves the strip.
    #[test]
    fn an_answer_whose_price_our_user_corrects_is_wrong_and_not_answered() {
        for (purpose, reason) in [("answer", "fact_changed"), ("reply", "answered")] {
            let mut call = Call::new();
            let text = "It is 5,000 riyals.";
            let other = json!({"value": 9_000, "unit": "SAR", "text": "9,000 riyals", "ears": 1});
            call.line(1_000, text, json!([fact(1, 1, ["amount", "SAR"], json!(5_000), text, "5,000 riyals", Some(other))]));
            // It names the line and not its price, which is still being checked.
            say(&mut call, 2_500, "say-1", json!({"purpose": purpose, "text": "They want 5,000 riyals.", "why": {"line_id": "them-1"}}));
            assert_eq!(came(&call, "say.text", "say-1"), 1, "{purpose}");
            command(&mut call, 3_000, "fact.pick", json!({"line_id": "them-1", "fact_id": "them-1/f1", "reading": 1}));
            assert_eq!(call.newest("fact.clear")["line"]["facts"][0]["value"], 9_000);
            assert_eq!(call.newest("say.gone")["reason"], reason, "{purpose}");
        }
    }

    /// A question about no line: its answer stands on its sources only. The newest line, in its `why`, says when it was asked.
    #[test]
    fn an_answer_with_sources_stays_when_the_newest_line_changes() {
        let page = json!({"kind": "web", "title": "Tax", "url": "https://example.com/tax", "checked_at": "2026-12-22T11:00:05+03:00", "quote": "The tax is 15 percent."});
        let again = |call: &mut Call, at: u64, n: u64, place: [u64; 2]| command(call, at, "line.listen_again", json!({"line_id": format!("them-{n}"), "at": place}));
        // The line is heard again before the answer comes, or after it.
        for is_before in [true, false] {
            let mut call = call();
            if is_before {
                again(&mut call, 5_500, 2, [10, 22]);
            }
            answer(&mut call, 6_000, json!({"text": "The tax is 15 percent.", "why": {"line_id": "them-2"}, "sources": [page]}));
            let before = call.sent.len();
            if !is_before {
                again(&mut call, 7_000, 2, [10, 22]);
            }
            call.until(20_000);
            call.put(21_000, "gone", json!({"side": "them", "ear_line": 3_000, "reason": "echo"}));
            assert!(call.kinds(before).contains(&"line.gone") && !call.kinds(before).contains(&"say.gone"), "{:?}", call.kinds(before));
        }
        // What it quotes from this call counts as before, and so does a line that is not there.
        let mut call = call();
        answer(&mut call, 6_000, json!({"why": {"line_id": "them-2"}, "sources": [page, quote(1, 1_000, "It is 5,000 riyals.")]}));
        again(&mut call, 7_000, 1, [6, 18]);
        assert_eq!(call.newest("say.gone")["reason"], "fact_changed");
        say(&mut call, 8_000, "say-3", json!({"purpose": "answer", "text": "The tax is 15 percent.", "why": {"line_id": "them-9"}, "sources": [page]}));
        assert_eq!(came(&call, "say.text", "say-3"), 0);
    }

    /// A fact that both ears heard in the same way, or with `other` as what one of them heard.
    pub(in crate::keeper) fn fact(line: u64, k: u64, [kind, unit]: [&str; 2], value: Value, text: &str, words: &str, other: Option<Value>) -> Value {
        let from = units(&text[..text.find(words).expect("the words")]);
        let (place, ears) = (json!([from, from + units(words)]), if other.is_some() { 1 } else { 2 });
        let mut reading = json!({"value": value, "text": words, "ears": ears});
        let mut fact = json!({"id": format!("them-{line}/f{k}"), "kind": kind, "value": value, "state": if other.is_some() { "checking" } else { "clear" }, "ears": ears,
            "tries": 0, "in_heard": place, "in_shown": place, "sound": [5_000, 5_900]});
        if !unit.is_empty() {
            (fact["unit"], reading["unit"]) = (json!(unit), json!(unit));
        }
        fact["readings"] = [Some(reading), other].into_iter().flatten().collect();
        fact
    }

    pub(in crate::keeper) fn came(call: &Call, kind: &str, id: &str) -> usize {
        let is_it = |message: &&Value| message["type"] == kind && [&message["data"]["id"], &message["data"]["card"]["id"]].iter().any(|its| **its == json!(id));
        call.sent.iter().filter(is_it).count()
    }

    #[test]
    fn a_card_that_our_user_has_answered_does_not_come_again() {
        for how in ["card.not_important", "card.wrong", "card.close"] {
            let mut call = call();
            price(&mut call, 6_000);
            command(&mut call, 8_000, how, json!({"card_id": "card-1"}));
            price(&mut call, 40_000);
            call.until(60_000);
            assert_eq!(came(&call, "check.card", "card-1"), 1, "{how}");
            // Once is enough for the relay, and nobody can answer what never came.
            command(&mut call, 60_100, how, json!({"card_id": "card-1"}));
            command(&mut call, 60_200, how, json!({"card_id": "card-9"}));
            assert_eq!(handed_on(&call), [how]);
        }
        // Nobody has answered it: it left because its price was doubted.
        let mut call = call();
        price(&mut call, 6_000);
        command(&mut call, 7_000, "line.listen_again", json!({"line_id": "them-2", "at": [10, 22]}));
        assert_eq!(call.newest("check.gone")["reason"], "fact_changed");
        call.until(20_000);
        price(&mut call, 20_000);
        assert_eq!(came(&call, "check.card", "card-1"), 2);
    }

    #[test]
    fn an_answer_to_a_card_counts_also_in_the_moment_a_question_takes_its_place() {
        let mut call = call();
        private(&mut call, 6_000, true);
        let text = "It is 15 percent.";
        call.line(6_100, text, json!([fact(3, 1, ["percent", ""], json!(15), text, "15 percent", Some(json!({"value": 50, "text": "50 percent", "ears": 1})))]));
        call.until(16_000);
        assert_eq!((&call.newest("check.card")["card"]["check"], &call.newest("check.gone")["card_id"]), (&json!(7), &json!("card-2")), "the question has its place");
        command(&mut call, 16_010, "card.not_important", json!({"card_id": "card-2"}));
        assert_eq!(handed_on(&call), ["card.not_important"]);
        call.until(60_000);
        assert_eq!(came(&call, "check.card", "card-2"), 1);
    }

    #[test]
    fn a_sentence_made_from_an_older_text_does_not_come() {
        let text = "It is 5,000 riyals for 8 pages.";
        for (id, made_from, comes) in [("say-1", "It is 5,000 riyals for 3 pages.", false), ("say-2", text, true)] {
            let mut call = call();
            let facts = [fact(3, 1, ["amount", "riyal"], json!(5_000), text, "5,000 riyals", None), fact(3, 2, ["number", ""], json!(8), text, "8", None)];
            call.line(5_000, text, json!(facts));
            let say = json!({"id": id, "purpose": "reply", "lang": "en", "text": "So that is 5,000 riyals?", "why": {"line_id": "them-3", "fact_id": "them-3/f1"}});
            call.put(7_500, "say", json!({"made_from": [{"line_id": "them-3", "text": made_from}], "item": say}));
            assert_eq!(came(&call, "say.text", id) == 1, comes, "{id}");
        }
    }

    #[test]
    fn what_was_missed_tells_only_what_is_settled_and_was_read_as_it_stands() {
        let (price, no) = ("It is 4,300 riyals.", "We can't pay 4,000 riyals.");
        let amount = |value: u64, text: &str, words: &str, other: Option<Value>| fact(3, 2, ["amount", "riyal"], json!(value), text, words, other);
        let not = |other: Option<Value>| fact(3, 1, ["not", ""], json!("not"), no, "can't", other);
        let rows = [
            ("a price in doubt", price, json!([amount(4_300, price, "4,300 riyals", Some(json!({"value": 4_000, "unit": "riyal", "text": "4,000 riyals", "ears": 1})))]), Some(price), false),
            ("an open not", no, json!([not(Some(json!({"value": null, "text": "can", "ears": 1}))), amount(4_000, no, "4,000 riyals", None)]), Some(no), false),
            ("all is clear", no, json!([not(None), amount(4_000, no, "4,000 riyals", None)]), Some(no), true),
            ("nobody says what it was made from", no, json!([not(None), amount(4_000, no, "4,000 riyals", None)]), None, false),
            ("made from another text", no, json!([not(None), amount(4_000, no, "4,000 riyals", None)]), Some("We can pay 4,000 riyals."), false),
        ];
        for (name, text, facts, made_from, comes) in rows {
            for at in [7_100, 14_000] {
                let mut call = call();
                call.line(5_000, text, facts.clone());
                let made_from: Vec<Value> = made_from.iter().map(|text| json!({"line_id": "them-3", "text": text})).collect();
                let say = json!({"id": "say-1", "purpose": "missed", "lang": "en", "points": [{"line_id": "them-3", "text": "They spoke about the price."}], "why": {"line_id": "them-3"}});
                call.put(at, "say", json!({"made_from": made_from, "item": say}));
                assert_eq!(came(&call, "say.text", "say-1") == 1, comes, "{name}, {at}");
            }
        }
    }

    /// The third line ends as it is here, or was cut off there. Nobody knows how a half goes on: "Let us begin now", but not with you.
    #[test]
    fn nothing_stands_on_a_line_that_was_cut() {
        const TEXT: &str = "Let us begin now";
        let mut wrong = Vec::new();
        for is_cut in [false, true] {
            let spoken = || {
                let mut call = call();
                call.put(5_900, "words", json!({"side": "them", "ear_line": 9_001, "start_ms": 5_000, "fixed": TEXT.split(' ').collect::<Vec<_>>(), "lang": "en"}));
                if !is_cut {
                    call.put(6_000, "end", json!({"side": "them", "ear_line": 9_001, "start_ms": 5_000, "end_ms": 5_900, "text": TEXT, "lang": "en"}));
                }
                call.put(6_100, "words", json!({"side": "them", "ear_line": 9_002, "start_ms": 6_050, "fixed": ["So"], "lang": "en"}));
                call.put(6_800, "settled", json!({"line_id": "them-3", "made_from": TEXT, "shown": {"text": TEXT, "from": "ear1"}, "ears": 2, "ear2": {"ms": 900, "agrees": true}, "facts": []}));
                assert_eq!(call.newest("line.settled")["line"]["id"], "them-3");
                call
            };
            let made_from = json!([{"line_id": "them-3", "text": TEXT}]);
            let point = |line: u64, start: u64, text: &str| {
                let topic = json!({"id": "t-1", "names": {"en": "Point", "ar": "نقطة", "ur": "نکتہ"}});
                let offer = json!({"value": {"kind": "amount", "value": 4_000, "unit": "SAR"}, "by": "them", "state": "proposed", "proof": [quote(line, start, text)]});
                json!({"state": "draft", "items": [{"id": "ag-1", "version": 1, "topic": topic, "offer": offer}]})
            };

            let mut sentence = spoken();
            say(&mut sentence, 7_000, "say-1", json!({"text": "Good.", "why": {"line_id": "them-3"}}));
            let mut source = spoken();
            say(&mut source, 7_000, "say-1", json!({"text": "You said we begin.", "sources": [quote(3, 5_000, TEXT)]}));
            let mut missed = spoken();
            missed.put(7_000, "say", json!({"made_from": made_from, "item": {"id": "say-1", "purpose": "missed", "lang": "en", "points": [{"line_id": "them-3", "text": "They want to begin."}], "why": {"line_id": "them-3"}}}));
            let mut card = spoken();
            let proof = json!([quote(3, 5_000, TEXT)]);
            let because = json!({"line_id": "them-2", "fact_id": "them-2/f1"});
            card.put(7_000, "card", json!({"made_from": [], "item": {"id": "card-3", "check": 3, "level": "amber", "title_key": "check.extra_work", "proof": proof, "why": because}}));
            let mut deal = spoken();
            deal.put(7_000, "agreed", json!({"made_from": made_from, "item": point(3, 5_000, TEXT)}));

            for (name, call, kind) in [("a sentence", sentence, "say.text"), ("a source", source, "say.text"), ("what was missed", missed, "say.text"), ("a card", card, "check.card"), ("a point of the deal", deal, "agreed.changed")] {
                let has_come = call.kinds(0).contains(&kind) && (kind != "agreed.changed" || call.newest(kind)["items"].as_array().is_some_and(|items| !items.is_empty()));
                if has_come == is_cut {
                    wrong.push(format!("{name}, cut {is_cut}: came {has_come}"));
                }
            }
        }
        assert!(wrong.is_empty(), "{wrong:#?}");
    }

    #[test]
    fn nobody_says_yes_to_nothing() {
        let topic = json!({"id": "t-1", "names": {"en": "Price", "ar": "السعر", "ur": "قیمت"}});
        let limit = json!({"value": {"kind": "amount", "value": 4_300, "unit": "SAR"}, "by": "me", "state": "yes_me", "proof": [quote(2, 3_000, "Now it is 4,000 riyals.")]});
        // Before the rule is known, and after it: it takes the only value out of the deal.
        for (name, items, has_rule) in [
            ("no point", json!([]), false),
            ("a point nobody spoke about", json!([{"id": "ag-1", "version": 0, "topic": topic}]), false),
            ("the only value was a limit", json!([{"id": "ag-1", "version": 1, "topic": topic, "offer": limit}]), true),
        ] {
            for state in ["reading_back", "waiting_them", "waiting_me", "agreed"] {
                let mut call = call();
                call.put(6_000, "agreed", json!({"made_from": [], "item": {"state": state, "items": items}}));
                if has_rule {
                    private(&mut call, 6_050, true);
                }
                assert_eq!(call.newest("agreed.changed")["state"], "draft", "{name}, {state}");
                call.put(6_100, "relay", json!("away"));
                command(&mut call, 6_300, "agreed.they_said_yes", json!({}));
                assert_eq!(call.newest("agreed.changed")["state"], "draft", "{name}, {state}: a yes by hand");
                assert!(handed_on(&call).is_empty(), "{name}, {state}");
            }
        }
    }

    #[test]
    fn a_card_shows_only_what_its_fact_says() {
        let amount = |value: u64| json!({"kind": "amount", "value": value, "unit": "SAR"});
        let monthly = json!({"kind": "amount", "value": 4_000, "unit": "SAR", "per": "month"});
        let (with, without) = (json!({"line_id": "them-2", "fact_id": "them-2/f1"}), json!({"line_id": "them-2"}));
        let rows = [
            ("the price of its line", amount(4_000), &with, true),
            ("another price", amount(3_000), &with, false),
            ("something else than a price", json!({"kind": "percent", "value": 50}), &with, false),
            ("a price and no fact for it", amount(3_000), &without, false),
            ("nobody said a month", monthly, &with, false),
        ];
        for (name, now, why, comes) in rows {
            let mut call = call();
            let card = json!({"id": "card-1", "check": 1, "level": "amber", "title_key": "check.price_changed", "vars": {"agreed": amount(5_000), "now": now},
                "proof": [quote(1, 1_000, "It is 5,000 riyals.")], "why": why});
            call.put(6_000, "card", json!({"made_from": [], "item": card}));
            assert_eq!(came(&call, "check.card", "card-1") == 1, comes, "{name}");
        }
        // "Thirty?" after "fifty percent": what a number without a unit means is for the checks to say.
        let (first, text) = ("Fifty percent first.", "Or 30?");
        let mut call = call();
        call.line(5_000, first, json!([fact(3, 1, ["percent", ""], json!(50), first, "Fifty percent", None)]));
        call.line(6_000, text, json!([fact(4, 1, ["number", ""], json!(30), text, "30", None)]));
        let part = |value: u64| json!({"kind": "percent", "value": value});
        let card = json!({"id": "card-1", "check": 2, "level": "amber", "title_key": "check.changed_in_call", "vars": {"before": part(50), "now": part(30)},
            "proof": [{"kind": "this_call", "line_id": "them-3", "start_ms": 5_000, "end_ms": 5_900, "said_by": "them", "quote": first, "quote_lang": "en"}],
            "why": {"line_id": "them-4", "fact_id": "them-4/f1"}});
        call.put(8_000, "card", json!({"made_from": [], "item": card}));
        assert_eq!(came(&call, "check.card", "card-1"), 1);
    }

    /// "The launch is on the 28th.": the check has worked out which month and which year that is, and the card says them. It is the same day. Another
    /// day or another month is not what the line says.
    #[test]
    fn a_card_about_a_day_has_the_month_and_the_year_that_nobody_said() {
        let (day, date) = (json!({"day": 28}), json!({"day": 28, "month": 1}));
        let [whole, other_day, other_month] = [json!({"day": 28, "month": 1, "year": 2027}), json!({"day": 29, "month": 1, "year": 2027}), json!({"day": 28, "month": 2, "year": 2027})];
        let rows = [
            ("en", "The launch is on the 28th.", "28th", &day, &whole, true),
            ("ar", "الإطلاق يوم 28.", "28", &day, &whole, true),
            ("ur", "لانچ 28 تاریخ کو ہے۔", "28 تاریخ", &day, &whole, true),
            ("en", "The launch is on 28 January.", "28 January", &date, &whole, true),
            ("ar", "الإطلاق يوم 28 يناير.", "28 يناير", &date, &whole, true),
            ("ur", "لانچ 28 جنوری کو ہے۔", "28 جنوری", &date, &whole, true),
            ("en", "The launch is on the 28th.", "28th", &day, &other_day, false),
            ("en", "The launch is on 28 January.", "28 January", &date, &other_month, false),
        ];
        let mut wrong = Vec::new();
        for (lang, text, words, heard, now, comes) in rows {
            let mut call = call();
            call.line_in(lang, 5_000, text, json!([fact(3, 1, ["date", ""], heard.clone(), text, words, None)]));
            let vars = json!({"agreed": {"kind": "date", "value": {"day": 14, "month": 1}}, "now": {"kind": "date", "value": now}});
            let card = json!({"id": "card-1", "check": 1, "level": "amber", "title_key": "check.deal_changed", "vars": vars,
                "proof": [quote(1, 1_000, "It is 5,000 riyals.")], "why": {"line_id": "them-3", "fact_id": "them-3/f1"}});
            call.put(8_000, "card", json!({"made_from": [], "item": card}));
            if (came(&call, "check.card", "card-1") == 1) != comes {
                wrong.push(format!("{text} {now}: must come {comes}"));
            }
        }
        assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
    }

    #[test]
    fn a_page_of_the_web_is_named_only_with_a_safe_address() {
        for (url, comes) in [("https://zatca.gov.sa/vat", true), ("http://zatca.gov.sa/vat", false), ("javascript:alert(1)", false), ("file:///etc/passwd", false)] {
            let mut call = call();
            let page = json!({"kind": "web", "url": url, "title": "VAT", "quote": "The rate is five.", "checked_at": "2026-12-22T11:00:00+03:00"});
            say(&mut call, 6_000, "say-1", json!({"purpose": "answer", "text": "There is a tax.", "sources": [page]}));
            assert_eq!(came(&call, "say.text", "say-1") == 1, comes, "{url}");
        }
    }

    #[test]
    fn a_late_reader_gets_every_line_that_was_missed() {
        let mut call = call();
        missed(&mut call, 6_000, "say-1", &[("them-1", "The price was 5,000 riyals."), ("them-2", "The price is 4,000 riyals now.")]);
        assert_eq!(call.newest("say.text")["points"].as_array().map(Vec::len), Some(2));
        let parts = call.keeper.catch_up(None, Some(0));
        let snapshot: Value = serde_json::from_str(&parts[0].json).expect("a message");
        let mut lines: Vec<&str> = snapshot["data"]["lines"].as_array().expect("lines").iter().filter_map(|line| line["id"].as_str()).collect();
        lines.sort_unstable();
        assert_eq!(lines, ["them-1", "them-2"]);
    }
}
