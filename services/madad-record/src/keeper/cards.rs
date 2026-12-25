//! The open card, the sentence to say and the deal of this call: when they come, what they may stand on, and that they go
//! before it changes (contract, sections 2 and 6).

use std::collections::HashSet;

use madad_core::key_facts::said_numbers;
use serde::Serialize;
use serde_json::Value;

use super::line::{is_said, is_used, turns_the_line};
use super::places::{at, overlap, units};
use super::{Keeper, Phase};
use crate::facts;
use crate::input::{Away, By, FromChecks, MadeFrom, Reason};
use crate::record::{Agreed, AgreedState, Card, CardLevel, Fact, Level, Line, Moment, OfferState, Proof, Purpose, Say, State, Why, Worth};

/// Between two new cards, and as long as a card may wait for its turn. A question and a changed price never wait.
const BETWEEN_MS: u64 = 20_000;

pub struct Help {
    card: Option<OpenCard>,
    waiting: Vec<WaitingCard>,
    /// When the last new card came.
    last: Option<u64>,
    /// Cards that were on the screen, and sentences.
    shown: HashSet<String>,
    said: HashSet<String>,
    say: Option<Say>,
    /// Sentences whose card waits.
    says: Vec<Say>,
    deal: Agreed,
    /// Limits and words of our user's own rules, which no sentence may hold.
    secrets: Vec<Secret>,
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

enum Secret {
    Number(f64),
    Words(String),
}

impl Default for Help {
    fn default() -> Self {
        Help {
            card: None,
            waiting: Vec::new(),
            last: None,
            shown: HashSet::new(),
            said: HashSet::new(),
            say: None,
            says: Vec::new(),
            deal: Agreed { state: AgreedState::None, agreed_at: None, file_id: None, items: Vec::new() },
            secrets: Vec::new(),
        }
    }
}

/// The most important first: a question, then what changed in the deal, a deadline, a day off, a hint.
fn rank(card: &Card) -> usize {
    [7, 1, 2, 3, 4, 6, 5, 9, 8].iter().position(|check| *check == card.check).unwrap_or(9)
}

impl Help {
    /// When this card may take the place on the screen.
    fn turn_of(&self, waiting: &WaitingCard) -> u64 {
        let never_waits = waiting.is_back || matches!(waiting.card.check, 1 | 7);
        let after_last = self.last.filter(|_| !never_waits).map_or(0, |last| last + BETWEEN_MS);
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

/// What happens to a line: its next record, or nothing when it goes.
struct Step<'a> {
    before: &'a Line,
    next: Option<&'a Line>,
    /// The facts that will have another state or value, as they were.
    changed: Vec<&'a Fact>,
}

impl<'a> Step<'a> {
    fn new(before: &'a Line, next: Option<&'a Line>) -> Self {
        let is_changed = |old: &&Fact| {
            let now = next.and_then(|next| next.facts.iter().find(|fact| fact.id == old.id));
            now.is_none_or(|now| (now.state, &now.value, &now.unit, &now.per) != (old.state, &old.value, &old.unit, &old.per))
        };
        Step { before, next, changed: before.facts.iter().filter(is_changed).collect() }
    }

    /// Whether something that stands on this ground has to go first.
    fn takes(&self, ground: Ground) -> bool {
        if ground.line_id != self.before.id {
            return false;
        }
        let Some(next) = self.next else { return true };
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

fn place_of_quote(text: &str, quote: &str) -> Option<[usize; 2]> {
    let from = units(&text[..text.find(quote)?]);
    Some([from, from + units(quote)])
}

impl Keeper {
    // ---- what may be used

    /// The line, when this ground may be used: settled, clear and said, and no "not" or yes of the line is open. `asks`: a
    /// question may name a fact that is open.
    fn used(&self, ground: Ground, asks: bool) -> Option<&Line> {
        let entry = &self.lines[*self.by_id.get(ground.line_id)?];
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
        let is_open = line.facts.iter().any(|fact| turns_the_line(&fact.kind) && fact.state != State::Clear);
        (!is_open).then_some(line)
    }

    /// Whether a proof from this call says what its line says.
    fn is_proof(&self, proof: &Proof) -> bool {
        let Proof::ThisCall { start_ms, end_ms, said_by, quote, quote_lang, .. } = proof else { return true };
        let Some(line) = in_this_call(proof).and_then(|ground| self.used(ground, false)) else { return false };
        let Some(place) = place_of_quote(&line.shown.text, quote) else { return false };
        let is_open = line.facts.iter().any(|fact| fact.state != State::Clear && overlap(fact.in_shown, place));
        let is_inside = start_ms < end_ms && *start_ms >= line.start_ms && line.end_ms.is_some_and(|end| *end_ms <= end);
        *said_by == line.side && is_inside && line.lang.as_ref().is_none_or(|lang| lang == quote_lang) && !is_open
    }

    /// Whether a result still fits lines whose text changed after it was made: the words of every fact it names stood in its
    /// text too. Quotes are looked for in the present text anyway.
    fn is_about(&self, made_from: &[MadeFrom], grounds: &[Ground]) -> bool {
        made_from.iter().all(|made| {
            let Some(line) = self.by_id.get(&made.line_id).map(|i| &self.lines[*i].line) else { return false };
            made.text == line.shown.text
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
        // A card with something from our user's own rules is always private, also when its maker forgot to say so.
        card.private |= card.check == 6 || card.proof.iter().flatten().any(|proof| matches!(proof, Proof::Rule { .. }));
        if !self.is_right(&card) || !self.is_about(&made_from, &grounds_of(&card)) {
            self.counts.old_text += 1;
            return;
        }
        self.offer_card(card);
    }

    fn offer_card(&mut self, mut card: Card) {
        let now = self.now.steady_ms;
        card.since_ms = None;
        if let Some(open) = self.help.card.as_mut().filter(|open| open.card.id == card.id) {
            card.since_ms = open.card.since_ms;
            if card != open.card {
                open.card = card.clone();
                self.remember_secrets(&card);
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
        // The value on the card is the one its fact has now.
        let fact = why.fact_id.as_ref().and_then(|id| line.facts.iter().find(|fact| fact.id == *id));
        let is_its_value = match (fact, var("now").and_then(|now| serde_json::from_value::<Worth>(now).ok())) {
            (Some(fact), Some(now)) if matches!(card.check, 1 | 2 | 6) && now.kind == fact.kind => facts::same(&Fact { value: now.value, unit: now.unit, ..fact.clone() }, fact),
            _ => true,
        };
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
        self.remember_secrets(&card);
        self.send("check.card", &CardIn { card: &card });
        let help = &mut self.help;
        if !is_back {
            help.last = Some(now);
        }
        help.shown.insert(card.id.clone());
        let say = help.says.iter().position(|say| say.card_id.as_ref() == Some(&card.id)).map(|k| help.says.remove(k));
        help.card = Some(OpenCard { card, since: now });
        if let Some(say) = say {
            self.show_say(say);
        }
    }

    /// The checks take a card back.
    pub(super) fn card_gone(&mut self, away: &Away) {
        self.help.waiting.retain(|waiting| waiting.card.id != away.id);
        self.close_card(&away.id, away.reason);
    }

    /// `false`: this card is not open.
    pub(super) fn close_card(&mut self, id: &str, reason: Reason) -> bool {
        let is_open = self.help.card().is_some_and(|card| card.id == id);
        if is_open {
            self.help.card = None;
            self.send("check.gone", &CardGone { card_id: id, reason });
        }
        is_open
    }

    // ---- sentences

    /// A sentence to say, whole and checked.
    pub(super) fn say(&mut self, from: FromChecks<Say>) {
        let FromChecks { made_from, item: say } = from;
        // What our user asked for comes also when he wants no cards.
        let is_wanted = self.wants_help() || (say.purpose != Purpose::Reply && self.state.level == Level::Captions && self.state.state != Moment::After);
        if !is_wanted {
            self.counts.late += 1;
            return;
        }
        if !self.is_of_this_file(say.file_id.as_ref()) {
            return;
        }
        let ground = Ground::from(&say.why);
        let has_words = say.text.is_some() || say.note.is_some();
        let is_right = has_words && say.text.is_some() == say.lang.is_some() && self.used(ground, say.purpose == Purpose::Reply).is_some();
        if !is_right || !say.sources.iter().all(|proof| self.is_proof(proof)) || !self.is_about(&made_from, &[ground]) || self.help.said.contains(&say.id) || self.tells_secret(&say) {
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
        self.help.say = Some(say);
    }

    pub(super) fn say_gone(&mut self, away: &Away) {
        self.help.says.retain(|say| say.id != away.id);
        self.close_say(&away.id, away.reason);
    }

    pub(super) fn close_say(&mut self, id: &str, reason: Reason) -> bool {
        let is_there = self.help.sentence().is_some_and(|say| say.id == id);
        if is_there {
            self.help.say = None;
            self.send("say.gone", &SayGone { id, reason });
        }
        is_there
    }

    fn remember_secrets(&mut self, card: &Card) {
        if !card.private {
            return;
        }
        let limit = card.vars.as_ref().and_then(|vars| vars.get("limit")).and_then(|limit| limit.get("value")).and_then(Value::as_f64);
        self.help.secrets.extend(limit.map(Secret::Number));
        for proof in card.proof.iter().flatten() {
            if let Proof::Rule { text, .. } = proof {
                self.help.secrets.push(Secret::Words(text.clone()));
            }
        }
    }

    /// Whether a sentence holds something from our user's own rules that nobody has said in this call.
    fn tells_secret(&self, say: &Say) -> bool {
        let texts = [
            (say.text.as_deref(), say.lang.as_deref()),
            (say.meaning.as_ref().map(|words| words.text.as_str()), say.meaning.as_ref().map(|words| words.lang.as_str())),
            (say.note.as_ref().map(|words| words.text.as_str()), say.note.as_ref().map(|words| words.lang.as_str())),
        ];
        let was_said = |number: f64| self.lines.iter().flat_map(|entry| &entry.line.facts).any(|fact| fact.value.as_ref().and_then(Value::as_f64) == Some(number));
        texts.into_iter().filter_map(|(text, lang)| Some((text?, lang))).any(|(text, lang)| {
            self.help.secrets.iter().any(|secret| match secret {
                Secret::Words(words) => text.contains(words.as_str()),
                Secret::Number(number) => said_numbers(text, lang).contains(number) && !was_said(*number),
            })
        })
    }

    // ---- the deal

    pub(super) fn agreed(&mut self, from: FromChecks<Agreed>) {
        let FromChecks { made_from, item: deal } = from;
        if !self.is_of_this_file(deal.file_id.as_ref()) {
            return;
        }
        let proofs = || deal.items.iter().flat_map(|item| item.deal.iter().flat_map(|deal| &deal.proof).chain(item.offer.iter().flat_map(|offer| &offer.proof)));
        let grounds: Vec<Ground> = proofs().filter_map(in_this_call).collect();
        if !proofs().all(|proof| self.is_proof(proof)) || !self.is_about(&made_from, &grounds) {
            self.counts.old_text += 1;
            return;
        }
        self.set_deal(deal);
    }

    fn set_deal(&mut self, deal: Agreed) {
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

    // ---- before something changes

    /// A line gets another record: what stands on something that changes goes first.
    pub(super) fn take_back(&mut self, i: usize, next: &Line, by: Option<By>) {
        let before = self.lines[i].line.clone();
        let step = Step::new(&before, Some(next));
        if !step.changed.is_empty() || next.shown.text != before.shown.text {
            let is_answer = matches!(by, Some(By::Answer | By::Tap));
            self.take_back_for(&step, if is_answer { Reason::Answered } else { Reason::FactChanged });
        }
    }

    /// The line goes.
    pub(super) fn take_back_line(&mut self, i: usize) {
        let before = self.lines[i].line.clone();
        self.take_back_for(&Step::new(&before, None), Reason::LineGone);
    }

    fn take_back_for(&mut self, step: &Step, reason: Reason) {
        self.help.waiting.retain(|waiting| !grounds_of(&waiting.card).into_iter().any(|ground| step.takes(ground)));
        self.help.says.retain(|say| !step.takes(Ground::from(&say.why)));
        if let Some(card) = self.help.card().filter(|card| grounds_of(card).into_iter().any(|ground| step.takes(ground))) {
            // Only a question is answered by the fact it asks about.
            let reason = if reason == Reason::Answered && card.check != 7 { Reason::FactChanged } else { reason };
            let id = card.id.clone();
            self.close_card(&id, reason);
        }
        if let Some(say) = self.help.sentence().filter(|say| step.takes(Ground::from(&say.why))) {
            let id = say.id.clone();
            self.close_say(&id, reason);
        }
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
        // Nothing is read back or agreed any more: the points are as good as when they were said.
        (deal.state, deal.agreed_at) = (AgreedState::Draft, None);
        for item in &mut deal.items {
            if let Some(offer) = &mut item.offer {
                offer.state = OfferState::Proposed;
            }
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
