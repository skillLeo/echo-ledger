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
    /// Cards that were on the screen, and sentences.
    shown: HashSet<String>,
    said: HashSet<String>,
    say: Option<Say>,
    /// Sentences whose card waits.
    says: Vec<Say>,
    deal: Agreed,
    /// What our user did by hand with the last read back. The relay may not know it yet.
    by_hand: Option<ByHand>,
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

#[derive(PartialEq)]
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
fn rank(card: &Card) -> usize {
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
    [Ground::from(&say.why)].into_iter().chain(say.sources.iter().filter_map(in_this_call))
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

    /// "What did I miss?" tells of whole lines: a clear fact of one of them that is doubted now is enough.
    fn takes_points(&self, say: &Say) -> bool {
        say.points.iter().any(|point| point.line_id == self.before.id) && self.next.is_none_or(|next| next.shown.text != self.before.shown.text || self.changed.iter().any(|fact| fact.state == State::Clear))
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

/// Nothing is read back or agreed any more: the points are as good as when they were said.
fn nothing_is_agreed(deal: &mut Agreed) {
    (deal.state, deal.agreed_at) = (AgreedState::Draft, None);
    for offer in deal.items.iter_mut().filter_map(|item| item.offer.as_mut()) {
        offer.state = OfferState::Proposed;
    }
}

fn place_of_quote(text: &str, quote: &str) -> Option<[usize; 2]> {
    let from = units(&text[..text.find(quote)?]);
    Some([from, from + units(quote)])
}

fn is_rule(proof: &Proof) -> bool {
    matches!(proof, Proof::Rule { .. })
}

/// The words that prove a value to both sides: what was said, and what stands in a document. Not what our user wrote alone.
fn quote_of(proof: &Proof) -> Option<(&str, &str)> {
    match proof {
        Proof::ThisCall { quote, quote_lang, .. } | Proof::Document { quote, quote_lang, .. } => Some((quote, quote_lang)),
        Proof::Call(call) | Proof::VoiceNote(call) => Some((&call.quote, &call.quote_lang)),
        _ => None,
    }
}

/// What our user wrote himself, in a language nobody knows.
fn notes_of(proof: &[Proof]) -> impl Iterator<Item = (&str, Option<&str>)> {
    proof.iter().filter_map(|proof| if let Proof::User { text, .. } = proof { Some((text.as_str(), None)) } else { None })
}

/// Whether a card stands on one of our user's own rules.
fn is_own(card: &Card) -> bool {
    card.check == 6 || card.proof.iter().flatten().any(is_rule)
}

fn texts_of(names: &Names) -> [(&str, &str); 3] {
    [(&names.en, "en"), (&names.ar, "ar"), (&names.ur, "ur")]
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
        // Always private, also when its maker forgot to say so.
        card.private |= is_own(&card) || self.card_tells(&card);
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
            Some(say) if self.tells_secret(&say) => self.counts.old_text += 1,
            Some(say) => self.show_say(say),
            None => {}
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

    /// Another day of the week on the card: only one that is there, and that is good for both sides.
    pub(super) fn may_take_day(&self, card_id: &str, date: &str) -> bool {
        let days = self.help.card().filter(|card| card.id == card_id && card.check == 4).and_then(|card| card.vars.as_ref()?.get("days")?.as_array());
        days.is_some_and(|days| days.iter().any(|day| day.get("date").and_then(Value::as_str) == Some(date) && day.get("off").and_then(Value::as_bool) == Some(false)))
    }

    // ---- sentences

    /// The points of "What did I miss?" that may be shown, with the line of the newest one. `false`: there is none, or the
    /// sentence carries more than points. A source could bring one of our user's own rules.
    fn missed(&self, say: &mut Say, made_from: &[MadeFrom]) -> bool {
        let line_of = |id: &str| self.by_id.get(id).map(|i| &self.lines[*i]).filter(|entry| entry.phase == Phase::Settled).map(|entry| &entry.line);
        say.points.retain(|point| {
            line_of(&point.line_id).is_some_and(|line| {
                let is_recent = line.end_ms.is_some_and(|end| end + MISSED_MS >= self.at_ms);
                is_recent && made_from.iter().all(|made| made.line_id != line.id || made.text == line.shown.text)
            })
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
            if self.missed(&mut say, &made_from) && !self.help.said.contains(&say.id) && !self.tells_secret(&say) {
                self.show_say(say);
            } else {
                self.counts.old_text += 1;
            }
            return;
        }
        let ground = Ground::from(&say.why);
        let has_words = (say.text.is_some() || say.note.is_some()) && say.points.is_empty();
        // A sentence may stand on a page, a document or a call, never on one of our user's own rules (section 6.2).
        let is_right =
            has_words && say.text.is_some() == say.lang.is_some() && self.used(ground, say.purpose == Purpose::Reply).is_some() && !say.sources.iter().any(is_rule);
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

    /// The limit of a rule, its text and every number in the text, also of a card that is not taken. An open sentence that holds
    /// one of them goes at once, and so does a value of the deal. An open card that does is private from now on.
    pub(super) fn remember_secrets(&mut self, card: &Card) {
        if !card.private && !is_own(card) {
            return;
        }
        let limit = card.vars.as_ref().and_then(|vars| vars.get("limit")).and_then(|limit| limit.get("value")).and_then(Value::as_f64);
        let mut found: Vec<Secret> = limit.map(Secret::Number).into_iter().collect();
        for proof in card.proof.iter().flatten() {
            if let Proof::Rule { text, .. } = proof {
                // Nobody says in which language our user wrote it.
                found.extend(["en", "ar", "ur"].into_iter().flat_map(|lang| said_numbers(text, Some(lang))).map(Secret::Number));
                found.extend((!text.trim().is_empty()).then(|| Secret::Words(text.trim().to_string())));
            }
        }
        let before = self.help.secrets.len();
        for secret in found {
            if !self.help.secrets.contains(&secret) {
                self.help.secrets.push(secret);
            }
        }
        if self.help.secrets.len() == before {
            return;
        }
        if let Some(id) = self.help.sentence().filter(|say| self.tells_secret(say)).map(|say| say.id.clone()) {
            self.close_say(&id, Reason::Expired);
        }
        let mut deal = self.help.deal.clone();
        self.keep_for_both(&mut deal);
        self.set_deal(deal);
        if let Some(card) = self.help.card().filter(|card| !card.private && self.card_tells(card)).cloned() {
            self.offer_card(Card { private: true, ..card });
        }
    }

    /// Whether a card tells one of our user's own rules. What proves it may say it.
    fn card_tells(&self, card: &Card) -> bool {
        if self.help.secrets.is_empty() {
            return false;
        }
        let proof = card.proof.as_deref().unwrap_or_default();
        let quoted: Vec<f64> = proof.iter().filter_map(quote_of).flat_map(|(text, lang)| said_numbers(text, Some(lang))).collect();
        let is_known = |number: f64| self.was_said(number) || quoted.contains(&number);
        let names = card.topic.iter().flat_map(|topic| texts_of(&topic.names)).map(|(text, lang)| (text, Some(lang)));
        let is_told = names.chain(notes_of(proof)).any(|(text, lang)| self.is_secret(text, lang, is_known));
        is_told || card.vars.iter().flatten().any(|(name, value)| self.value_tells(name, value, &is_known))
    }

    fn value_tells(&self, name: &str, value: &Value, is_known: &impl Fn(f64) -> bool) -> bool {
        // An id or a time is no value.
        if ["id", "ids"].contains(&name) || ["_id", "_ids", "_ms"].iter().any(|end| name.ends_with(end)) {
            return false;
        }
        match value {
            Value::Number(number) => number.as_f64().is_some_and(|number| self.help.secrets.contains(&Secret::Number(number)) && !is_known(number)),
            Value::String(text) => ["en", "ar", "ur"].into_iter().any(|lang| self.is_secret(text, Some(lang), is_known)),
            Value::Array(values) => values.iter().any(|value| self.value_tells("", value, is_known)),
            Value::Object(fields) => fields.iter().any(|(name, value)| self.value_tells(name, value, is_known)),
            _ => false,
        }
    }

    /// Whether these words hold something from our user's own rules. A number may stand there when the other side knows it.
    fn is_secret(&self, text: &str, lang: Option<&str>, is_known: impl Fn(f64) -> bool) -> bool {
        self.help.secrets.iter().any(|secret| match secret {
            Secret::Words(words) => text.contains(words.as_str()),
            Secret::Number(number) => said_numbers(text, lang).contains(number) && !is_known(*number),
        })
    }

    /// Whether somebody said this number in this call.
    fn was_said(&self, number: f64) -> bool {
        self.lines.iter().flat_map(|entry| &entry.line.facts).any(|fact| fact.value.as_ref().and_then(Value::as_f64) == Some(number))
    }

    fn tells_secret(&self, say: &Say) -> bool {
        let more = say.meaning.iter().chain(&say.note).map(|words| (words.text.as_str(), Some(words.lang.as_str())));
        let own = say.text.iter().chain(say.points.iter().map(|point| &point.text)).map(|text| (text.as_str(), say.lang.as_deref()));
        let mut texts = own.chain(more).chain(notes_of(&say.sources));
        texts.any(|(text, lang)| self.is_secret(text, lang, |number| self.was_said(number)))
    }

    // ---- the deal

    pub(super) fn agreed(&mut self, from: FromChecks<Agreed>) {
        let FromChecks { made_from, item: mut deal } = from;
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
        self.set_deal(deal);
    }

    /// The deal is for both sides. A value is not taken when nothing proves it, and when it stands on one of our user's own rules
    /// or tells one.
    fn keep_for_both(&self, deal: &mut Agreed) {
        let mut is_less = false;
        deal.items.retain_mut(|item| {
            let is_named = !texts_of(&item.topic.names).iter().any(|(text, lang)| self.is_secret(text, Some(lang), |number| self.was_said(number)));
            let goes = item.deal.take_if(|deal| !is_named || !self.is_for_both(&deal.value, &deal.proof)).is_some()
                | item.offer.take_if(|offer| !is_named || !self.is_for_both(&offer.value, &offer.proof)).is_some();
            is_less |= goes;
            is_named && (!goes || item.deal.is_some() || item.offer.is_some())
        });
        if is_less && deal.state == AgreedState::Agreed {
            (deal.state, deal.agreed_at) = (AgreedState::Draft, None);
        }
    }

    fn is_for_both(&self, value: &Worth, proof: &[Proof]) -> bool {
        let quoted: Vec<f64> = proof.iter().filter_map(quote_of).flat_map(|(text, lang)| said_numbers(text, Some(lang))).collect();
        let is_known = |number: f64| self.was_said(number) || quoted.contains(&number);
        let number = value.value.as_ref().and_then(Value::as_f64);
        let is_limit = number.is_some_and(|number| self.help.secrets.contains(&Secret::Number(number)) && !is_known(number));
        let names = value.names.iter().flat_map(texts_of).map(|(text, lang)| (text, Some(lang)));
        !proof.is_empty() && !proof.iter().any(is_rule) && !is_limit && !names.chain(notes_of(proof)).any(|(text, lang)| self.is_secret(text, lang, is_known))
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
        let is_all = deal.items.iter().all(|item| item.offer.is_none());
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
        self.help.says.retain(|say| !grounds_of_words(say).any(|ground| step.takes(ground)));
        if let Some(card) = self.help.card().filter(|card| grounds_of(card).into_iter().any(|ground| step.takes(ground))) {
            // Only a question is answered by the fact it asks about.
            let reason = if reason == Reason::Answered && card.check != 7 { Reason::FactChanged } else { reason };
            let id = card.id.clone();
            self.close_card(&id, reason);
        }
        if let Some(say) = self.help.sentence().filter(|say| grounds_of_words(say).any(|ground| step.takes(ground)) || step.takes_points(say)) {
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
mod tests {
    use serde_json::{Value, json};

    use crate::keeper::testing::Call;
    use crate::output::Job;

    const RULE: &str = "Never below 4,300 riyals.";

    /// A call in which the other side said two prices, both clear.
    fn call() -> Call {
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

    fn quote(n: u64, start: u64, text: &str) -> Value {
        json!({"kind": "this_call", "line_id": format!("them-{n}"), "start_ms": start, "end_ms": start + 900, "said_by": "them", "quote": text, "quote_lang": "en"})
    }

    fn rule() -> Value {
        json!({"kind": "rule", "rule_id": "u-1", "text": RULE})
    }

    /// A card about a changed price: it never waits.
    fn price(call: &mut Call, at: u64) {
        let vars = json!({"agreed": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "now": {"kind": "amount", "value": 4_000, "unit": "SAR"}});
        let card = json!({"id": "card-1", "check": 1, "level": "amber", "title_key": "check.price_changed", "vars": vars,
            "proof": [quote(1, 1_000, "It is 5,000 riyals.")], "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        call.put(at, "card", json!({"made_from": [], "item": card}));
    }

    /// A card about our user's lowest price: it waits while the other one is open. `limit`: as a number, not only in the text.
    fn private(call: &mut Call, at: u64, limit: bool) {
        let mut vars = json!({"op": "at_least", "now": {"kind": "amount", "value": 4_000, "unit": "SAR"}});
        if limit {
            vars["limit"] = json!({"kind": "amount", "value": 4_300, "unit": "SAR"});
        }
        let card = json!({"id": "card-2", "check": 6, "level": "amber", "title_key": "check.your_rule", "vars": vars, "proof": [rule()],
            "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        call.put(at, "card", json!({"made_from": [], "item": card}));
    }

    fn say(call: &mut Call, at: u64, id: &str, more: Value) {
        let mut say = json!({"id": id, "purpose": "reply", "lang": "en", "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        say.as_object_mut().expect("an object").extend(more.as_object().expect("an object").clone());
        call.put(at, "say", json!({"made_from": [], "item": say}));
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
        for (proof, is_secret) in [(quote(1, 1_000, "It is 5,000 riyals."), true), (paper, false)] {
            // The rule is known before the card comes, or only after it.
            for is_first in [true, false] {
                let mut call = call();
                let vars = json!({"limit": {"kind": "amount", "value": 4_300, "unit": "SAR"}});
                let card = json!({"id": "card-1", "check": 1, "level": "amber", "title_key": "check.price_changed", "vars": vars, "proof": [proof],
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
                let shown = call.newest("check.card")["card"].clone();
                assert_eq!((&shown["id"], shown.get("private").is_some()), (&json!("card-1"), is_secret), "the rule first: {is_first}");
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

    fn command(call: &mut Call, at: u64, name: &str, data: Value) {
        let id = format!("k-{at}-{name}-{data}");
        call.put(at, "command", json!({"command": name, "command_id": id, "call": "c_1", "data": data}));
    }

    /// The commands that others got.
    fn handed_on(call: &Call) -> Vec<String> {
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
            news.as_object_mut().expect("a deal").shift_remove("agreed_at");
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
        call.put(at, "say", json!({"made_from": [{"line_id": "them-2", "text": "Now it is 4,000 riyals."}], "item": say}));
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
