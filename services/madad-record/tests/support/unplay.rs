//! From the messages of a saved call back to what must have gone in, and when. What the keeper does by itself gives no
//! input: the red card of check 7, an answer that closes a question, the limits, what leaves when a fact changes or the
//! call ends.

use std::collections::BTreeMap;

use madad_core::settle::NOT_SURE;
use madad_record::input::{
    Away, By, Command, End, FactNews, FromChecks, FromDeal, Gone, GoneReason, HeardWord, Input, Live, MadeFrom, Name, Reason, Relay as Link, Settled,
    Translated, Words,
};
use madad_record::output::Job;
use madad_record::record::{Agreed, CallState, Card, Fact, Line, Moment, Proof, Say, Shown, Side, State, TranslationState, Why};
use serde::Deserialize;
use serde_json::{Map, Value, json};

use super::judge::{reads, same, worth};
use super::reader::Reader;
use super::run::{Begin, Fed, Relay};
use super::saved::{Envelope, START, Saved, Sent};
use super::text::{Units, split, words};

/// A call as inputs. The ids in it are those of the one who wrote it down; `ids` finds those the keeper gives.
#[derive(Clone)]
pub struct Script {
    pub name: String,
    pub begin: Begin,
    pub moves: Vec<Fed>,
    pub ids: Ids,
}

type Heard = [usize; 2];

/// A line is found by its side and its start, a fact by its place in what ear 1 heard, the card of check 7 by its fact.
#[derive(Clone, Default)]
pub struct Ids {
    pub lines: BTreeMap<String, (Side, u64)>,
    /// Fact → its line, its kind and its place in `heard`.
    pub facts: BTreeMap<String, (String, String, Heard)>,
    /// A card the keeper makes itself → its reason.
    pub cards: BTreeMap<String, Why>,
    /// Results are made from what the keeper shows, also where that is not what was written down.
    pub follows: bool,
    here: BTreeMap<(u8, u64), String>,
    asks: Vec<(String, Why)>,
    asked: BTreeMap<String, String>,
}

impl Ids {
    pub fn line(&self, id: &str) -> String {
        let here = self.lines.get(id).and_then(|(side, start)| self.here.get(&(*side as u8, *start)));
        here.cloned().unwrap_or_else(|| id.to_string())
    }

    /// The fact of the line as it is now that stands where the written one stood.
    fn find<'a>(&self, id: &str, line: Option<&'a Line>) -> Option<&'a Fact> {
        let (_, kind, place) = self.facts.get(id)?;
        let covers = |fact: &&Fact| fact.in_heard.is_some_and(|here| here[0] < place[1] && place[0] < here[1]);
        let facts = &line?.facts;
        facts.iter().filter(covers).find(|fact| fact.kind == *kind).or_else(|| facts.iter().find(covers))
    }

    pub fn fact(&self, id: &str, seen: &Reader) -> Option<String> {
        let line = self.line(&self.facts.get(id)?.0);
        self.find(id, seen.lines.get(&line)).map(|fact| fact.id.clone())
    }

    fn why(&self, why: &mut Why, seen: &Reader) {
        if let Some(id) = &why.fact_id {
            why.fact_id = Some(self.fact(id, seen).unwrap_or_else(|| id.clone()));
        }
        why.line_id = self.line(&why.line_id);
    }

    fn proofs(&self, list: &mut [Proof], seen: &Reader) {
        for proof in list {
            if let Proof::ThisCall { line_id, fact_id, .. } = proof {
                if let Some(id) = fact_id {
                    *id = self.fact(id, seen).unwrap_or_else(|| id.clone());
                }
                *line_id = self.line(line_id);
            }
        }
    }

    fn made_from(&self, list: &mut [MadeFrom], seen: &Reader) {
        for one in list {
            one.line_id = self.line(&one.line_id);
            if let Some(line) = seen.lines.get(&one.line_id).filter(|_| self.follows) {
                one.text.clone_from(&line.shown.text);
            }
        }
    }

    /// The fact as the ears of the relay would send it: with the id, the kind, the readings and the place of the keeper's own
    /// record. `text` is what its place belongs to, `words` stand there from now on.
    fn news(&self, fact: &mut Fact, line: Option<&Line>, text: &str, words: Option<&mut String>) {
        // Whoever answers a question of the keeper says the keeper's own id already. Read as one of the call that was written down it was
        // another fact of the line now and then: the value of one with the place and the words of the other, which no relay sends.
        let is_asked = |here: &&Fact| here.id == fact.id && here.kind == fact.kind && here.in_shown == fact.in_shown;
        let own = line.and_then(|line| line.facts.iter().find(is_asked));
        let Some(here) = own.or_else(|| self.find(&fact.id, line)) else { return fact.id.clear() };
        fact.id.clone_from(&here.id);
        fact.kind.clone_from(&here.kind);
        fact.in_heard = here.in_heard;
        fact.sound = here.sound;
        if line.is_some_and(|line| line.shown.text == text) && fact.in_shown != here.in_shown {
            other_place(&Units::new(text), fact, here.in_shown, words);
        }
        for reading in &mut fact.readings {
            if let Some(known) = here.readings.iter().find(|one| same(reads(one), reads(reading))) {
                reading.text.clone_from(&known.text);
                reading.unit.clone_from(&known.unit);
            }
        }
        if let Some(mine) = fact.readings.iter().find(|one| same(reads(one), worth(fact))) {
            fact.unit.clone_from(&mine.unit);
        }
    }

    fn settled(&self, one: &mut Settled, seen: &Reader) {
        one.line_id = self.line(&one.line_id);
        let line = seen.lines.get(&one.line_id);
        for fact in &mut one.facts {
            self.news(fact, line, &one.shown.text, None);
        }
        // The answer holds every fact of the line, also one that nobody wrote down: both ears heard it.
        let shown = Units::new(&one.shown.text);
        for here in line.map_or(&[][..], |line| &line.facts) {
            let place = here.in_shown;
            let taken = one.facts.iter().any(|fact| fact.id == here.id || (fact.in_shown[0] < place[1] && place[0] < fact.in_shown[1]));
            if taken || shown.wrong(place).is_some() {
                continue;
            }
            let mut fact = Fact { state: State::Clear, ears: Some(2), in_translation: None, ..here.clone() };
            fact.readings.iter_mut().for_each(|reading| reading.ears = 2);
            one.facts.push(fact);
        }
        one.facts.sort_by_key(|fact| fact.in_shown[0]);
    }
}

/// The same fact with a word more or less around it: "Friday the fifteenth" where "the fifteenth" was written down.
fn other_place(text: &Units, fact: &mut Fact, here: [usize; 2], words: Option<&mut String>) {
    let [from, to] = fact.in_shown;
    let between = |a: usize, b: usize| if a < b { text.at([a, b]) } else { Some(String::new()) };
    let (Some(front), Some(back)) = (between(here[0].min(from), here[0].max(from)), between(here[1].min(to), here[1].max(to))) else { return };
    if let Some(words) = words.filter(|words| !words.is_empty()) {
        let front = if here[0] < from { Some(format!("{front}{words}")) } else { words.strip_prefix(front.as_str()).map(String::from) };
        let whole =
            front.and_then(|words| if here[1] > to { Some(format!("{words}{back}")) } else { words.strip_suffix(back.as_str()).map(String::from) });
        let Some(whole) = whole else { return };
        *words = whole;
    }
    fact.in_shown = here;
}

impl Relay for Ids {
    fn see(&mut self, message: &Envelope) {
        if let Some(line) = message.data.get("line") {
            let (Ok(side), Some(start), Some(id)) = (Side::deserialize(&line["side"]), line["start_ms"].as_u64(), line["id"].as_str()) else {
                return;
            };
            self.here.entry((side as u8, start)).or_insert_with(|| id.to_string());
        } else if message.kind == "check.card" && message.data["card"]["check"] == 7 {
            let card = &message.data["card"];
            if let (Some(id), Ok(why)) = (card["id"].as_str(), Why::deserialize(&card["why"])) {
                self.asks.push((id.to_string(), why));
            }
        }
    }

    fn fit(&mut self, mut input: Input, seen: &Reader) -> Input {
        match &mut input {
            Input::Settled(one) => self.settled(one, seen),
            Input::Fact(one) => {
                one.line_id = self.line(&one.line_id);
                self.news(&mut one.fact, seen.lines.get(&one.line_id), &one.made_from, one.words.as_mut());
            }
            Input::Translation(one) => {
                one.line_id = self.line(&one.line_id);
                if let Some(asked) = self.asked.get(&one.line_id).filter(|_| self.follows) {
                    one.made_from.clone_from(asked);
                }
            }
            Input::NotHeardAgain(one) => {
                one.line_id = self.line(&one.line_id);
                if let Some(id) = one.fact_id.as_deref().and_then(|id| self.fact(id, seen)) {
                    one.fact_id = Some(id);
                }
            }
            Input::NotTranslated(one) => one.line_id = self.line(&one.line_id),
            Input::Card(one) => {
                self.made_from(&mut one.made_from, seen);
                self.proofs(one.item.proof.as_deref_mut().unwrap_or_default(), seen);
                if let Some(why) = &mut one.item.why {
                    self.why(why, seen);
                }
            }
            Input::Say(one) => {
                self.made_from(&mut one.made_from, seen);
                self.proofs(&mut one.item.sources, seen);
                self.why(&mut one.item.why, seen);
                if let Some(mut why) = one.item.card_id.as_ref().and_then(|card| self.cards.get(card)).cloned() {
                    self.why(&mut why, seen);
                    let own = self.asks.iter().rev().find(|(_, about)| *about == why);
                    one.item.card_id = own.map(|(id, _)| id.clone());
                }
            }
            Input::Agreed(one) => {
                self.made_from(&mut one.made_from, seen);
                for item in &mut one.item.items {
                    if let Some(deal) = &mut item.deal {
                        self.proofs(&mut deal.proof, seen);
                    }
                    if let Some(offer) = &mut item.offer {
                        self.proofs(&mut offer.proof, seen);
                    }
                }
            }
            Input::Command(one) => {
                if let Some(id) = one.data.get("fact_id").and_then(Value::as_str).and_then(|id| self.fact(id, seen)) {
                    one.data.insert("fact_id".into(), id.into());
                }
                if let Some(id) = one.data.get("line_id").and_then(Value::as_str).map(|id| self.line(id)) {
                    one.data.insert("line_id".into(), id.into());
                }
            }
            _ => {}
        }
        input
    }

    fn answer(&mut self, job: &Job, _seen: &Reader) -> Vec<(u64, Input)> {
        if let Job::Translate(job) = job {
            self.asked.insert(job.line_id.clone(), job.text.clone());
        }
        Vec::new()
    }
}

/// How long the relay needs for a translation after the words changed.
const TRANSLATES_MS: u64 = 40;

struct Unplay<'a> {
    call: &'a Saved,
    names: Vec<Name>,
    moves: Vec<Fed>,
    ids: Ids,
    before: Reader,
    /// Since when a fact is in its state, how often our user asked for it, and the lines whose first try came with the answer.
    since: BTreeMap<String, u64>,
    rounds: BTreeMap<String, u32>,
    begun: BTreeMap<String, bool>,
    commands: u32,
}

/// All that must have gone in for this call to come out.
pub fn unplay(call: &Saved) -> Script {
    let first = call.sent[0].message.as_ref().expect("a message");
    let state: CallState = CallState::deserialize(&first.data).expect("the first message is a call.state");
    let begin = Begin { call: first.call.clone(), state, hear_all_of_me: true, doubts_models: false };
    let names = names(call);
    let mut one = Unplay {
        call,
        moves: vec![Fed::new(0, Input::Relay(Link::On)), Fed::new(0, Input::Names(names.clone()))],
        names,
        ids: Ids { follows: true, ..Ids::default() },
        before: Reader::default(),
        since: BTreeMap::new(),
        rounds: BTreeMap::new(),
        begun: BTreeMap::new(),
        commands: 0,
    };
    for (k, sent) in call.sent.iter().enumerate() {
        let message = sent.message.as_ref().expect("a message of a saved call");
        if k > 0 {
            one.message(k, sent, message);
        }
        one.before.take(message);
    }
    one.moves.sort_by_key(|one| one.at);
    Script { name: call.name.clone(), begin, moves: one.moves, ids: one.ids }
}

/// The people of the call, as its lines and their translations write them. Two values that share a form are one
/// person: a line of the other side writes the same name in its own letters.
fn names(call: &Saved) -> Vec<Name> {
    let mut people: Vec<Vec<String>> = Vec::new();
    for sent in &call.sent {
        let Some(line) = sent.message.as_ref().and_then(|message| Line::deserialize(message.data.get("line")?).ok()) else { continue };
        for fact in line.facts.iter().filter(|fact| fact.kind == "name") {
            let Some(value) = fact.value.as_ref().and_then(Value::as_str) else { continue };
            let other = line.translation.as_ref().zip(fact.in_translation).and_then(|(translation, place)| Units::new(&translation.text).at(place));
            let mut forms: Vec<String> = std::iter::once(value.to_string()).chain(other).collect();
            people.retain_mut(|known| {
                let apart = !known.iter().any(|form| forms.contains(form));
                if !apart {
                    known.append(&mut forms);
                    forms = std::mem::take(known);
                }
                apart
            });
            let mut once: Vec<String> = Vec::new();
            for form in forms {
                if !once.contains(&form) {
                    once.push(form);
                }
            }
            people.push(once);
        }
    }
    people.into_iter().enumerate().map(|(k, forms)| Name { id: format!("n{}", k + 1), kind: Some("person".into()), forms }).collect()
}

fn read<T: for<'de> Deserialize<'de>>(value: &Value) -> T {
    T::deserialize(value).unwrap_or_else(|_| panic!("a message of a saved call has another shape"))
}

impl Unplay<'_> {
    /// Whoever hears a name knows the list too, and says which one it is: here in the list of [`names`], not in the one of the call that
    /// was saved.
    fn named(&self, mut fact: Fact) -> Fact {
        if fact.kind == "name" {
            let value = fact.value.as_ref().and_then(Value::as_str).unwrap_or_default();
            fact.name_id = self.names.iter().find(|name| name.forms.iter().any(|form| form == value)).map(|name| name.id.clone());
        }
        fact
    }

    fn message(&mut self, k: usize, sent: &Sent, message: &Envelope) {
        let at = sent.steady_ms - START;
        let data = &message.data;
        match message.kind.as_str() {
            "call.state" => self.state(at, data),
            "line.gone" => {
                let id = data["line_id"].as_str().expect("a line");
                let side = self.before.lines.get(id).map_or(Side::Them, |line| line.side);
                self.push(at, Input::Gone(Gone { side, ear_line: ear_line(id), reason: read::<GoneReason>(&data["reason"]) }));
            }
            "check.card" => {
                let mut card: Card = read(&data["card"]);
                if card.check == 7 {
                    self.ids.cards.insert(card.id.clone(), card.why.expect("a reason"));
                    return;
                }
                card.since_ms = None;
                let from = self.made_from(card.why.as_ref(), card.proof.as_deref().unwrap_or_default());
                self.push(at, Input::Card(FromChecks { made_from: from, item: card }));
            }
            "check.gone" => {
                let id = data["card_id"].as_str().expect("a card").to_string();
                if !self.ids.cards.contains_key(&id) {
                    self.gone(at, id, &data["reason"], "card.", "card_id", Input::CardGone);
                }
            }
            "say.text" => {
                let say: Say = read(data);
                let from = self.made_from(Some(&say.why), &say.sources);
                self.push(at, Input::Say(FromChecks { made_from: from, item: say }));
            }
            "say.gone" => self.gone(at, data["id"].as_str().expect("a sentence").to_string(), &data["reason"], "say.", "id", Input::SayGone),
            "agreed.changed" => {
                let deal: Agreed = read(data);
                if self.taken_back(k, sent.steady_ms, &deal) {
                    return;
                }
                let proofs: Vec<Proof> = proofs_of(&deal).cloned().collect();
                let from = self.made_from(None, &proofs);
                self.push(at, Input::Agreed(FromDeal { made_from: from, item: deal, keeps: Vec::new() }));
            }
            _ => self.line(at, message),
        }
    }

    fn push(&mut self, at: u64, input: Input) {
        self.moves.push(Fed::new(at, input));
    }

    /// Only what changed. The time of day comes with a start, a pause and a resume; otherwise the keeper counts it.
    fn state(&mut self, at: u64, data: &Value) {
        let old = serde_json::to_value(self.before.state.as_ref().expect("a state before")).expect("JSON");
        let (old, new) = (old.as_object().expect("an object"), data.as_object().expect("an object"));
        let mut fields: Map<String, Value> =
            new.iter().filter(|(field, value)| old.get(*field) != Some(value)).map(|(f, v)| (f.clone(), v.clone())).collect();
        fields.extend(old.keys().filter(|field| !new.contains_key(*field)).map(|field| (field.clone(), Value::Null)));
        if !fields.contains_key("state") {
            fields.remove("wall");
        }
        self.push(at, Input::Call(fields));
    }

    fn made_from(&self, why: Option<&Why>, proofs: &[Proof]) -> Vec<MadeFrom> {
        let of_call = proofs.iter().filter_map(|proof| if let Proof::ThisCall { line_id, .. } = proof { Some(line_id) } else { None });
        let mut ids: Vec<&String> = why.map(|why| &why.line_id).into_iter().chain(of_call).collect();
        ids.sort();
        ids.dedup();
        let text = |id: &String| self.before.lines.get(id).map(|line| line.shown.text.clone()).unwrap_or_default();
        ids.into_iter().map(|id| MadeFrom { line_id: id.clone(), text: text(id) }).collect()
    }

    /// A card or a sentence leaves: the checks say so, our user does, or it goes by itself.
    fn gone(&mut self, at: u64, id: String, reason: &Value, command: &str, field: &str, away: fn(Away) -> Input) {
        match read::<Reason>(reason) {
            reason @ (Reason::Answered | Reason::Expired) => self.push(at, away(Away { id, reason })),
            Reason::Closed => self.command(at, &format!("{command}close"), json!({ field: id })),
            Reason::NotImportant => self.command(at, "card.not_important", json!({ field: id })),
            Reason::Wrong => self.command(at, "card.wrong", json!({ field: id })),
            _ => {}
        }
    }

    fn command(&mut self, at: u64, command: &str, data: Value) {
        self.commands += 1;
        let data = data.as_object().expect("an object").clone();
        let call = self.call.sent[0].message.as_ref().expect("a message").call.clone();
        self.push(at, Input::Command(Command { command: command.into(), command_id: format!("k-{}", self.commands), call, data }));
    }

    /// The keeper itself takes back what stands on a line, just before that line changes.
    fn taken_back(&self, k: usize, now: u64, deal: &Agreed) -> bool {
        let stood: Vec<&Proof> = proofs_of(&self.before.agreed).filter(|proof| !proofs_of(deal).any(|one| one == *proof)).collect();
        let grew = proofs_of(deal).any(|proof| !proofs_of(&self.before.agreed).any(|one| one == proof));
        let soon = self.call.sent[k + 1..].iter().take_while(|sent| sent.steady_ms <= now + 20);
        !grew
            && soon.filter_map(|sent| sent.message.as_ref()).any(|message| {
                let id = message.data["line"]["id"].as_str().or(message.data["line_id"].as_str());
                stood.iter().any(|proof| matches!(proof, Proof::ThisCall { line_id, .. } if Some(line_id.as_str()) == id))
            })
    }

    fn line(&mut self, at: u64, message: &Envelope) {
        let line: Line = read(&message.data["line"]);
        let old = self.before.lines.get(&line.id).cloned();
        self.ids.lines.entry(line.id.clone()).or_insert((line.side, line.start_ms));
        for fact in line.facts.iter().filter(|fact| fact.in_heard.is_some()) {
            self.ids.facts.entry(fact.id.clone()).or_insert((line.id.clone(), fact.kind.clone(), fact.in_heard.expect("a place")));
        }
        match message.kind.as_str() {
            "line.words" => self.push(at, Input::Words(words_of(&line))),
            "line.final" => {
                let end = self.end_of(&line);
                self.push(at, Input::End(end));
            }
            "line.settled" => self.settled(at, &line),
            kind if kind.starts_with("fact.") => {
                let fact_id = message.data["fact_id"].as_str().expect("a fact").to_string();
                self.fact(at, kind, &line, old.as_ref(), &fact_id, message.data["by"].as_str());
            }
            _ => {}
        }
        self.translation(at, &message.kind, &line, old.as_ref());
        for fact in &line.facts {
            let before = old.as_ref().and_then(|old| old.facts.iter().find(|one| one.id == fact.id)).map(|one| one.state);
            if message.kind != "line.words" && (before != Some(fact.state) || message.kind == "line.final") {
                self.since.insert(fact.id.clone(), at);
            }
        }
    }

    /// Ear 1 was not sure of the words that an ear hears in another way later.
    fn end_of(&self, line: &Line) -> End {
        let later = |id: &str| {
            let records = self.call.sent.iter().filter_map(|sent| sent.message.as_ref()?.data.get("line"));
            records.filter(|record| record["id"] == line.id.as_str()).any(|record| {
                record["facts"]
                    .as_array()
                    .is_some_and(|facts| facts.iter().any(|fact| fact["id"] == id && fact["readings"].as_array().is_some_and(|r| r.len() > 1)))
            })
        };
        let unsure: Vec<Heard> = line.facts.iter().filter(|fact| later(&fact.id)).filter_map(|fact| fact.in_heard).collect();
        let heard = line.heard.as_ref().expect("a finished line");
        let whole = line.translation.as_ref().filter(|translation| translation.state == TranslationState::Settled);
        End {
            side: line.side,
            ear_line: ear_line(&line.id),
            start_ms: line.start_ms,
            end_ms: line.end_ms.expect("a finished line"),
            text: heard.text.clone(),
            words: heard_words(&heard.text, (line.start_ms, line.end_ms.expect("a finished line")), &line.facts, &unsure),
            conf: heard.conf,
            lang: line.lang.clone(),
            dialect: line.dialect.clone(),
            speaker: line.speaker.clone(),
            echo: line.echo,
            cut: line.cut,
            sound: line.sound,
            translation: whole.map(|translation| translation.text.clone()),
            ear1: None,
        }
    }

    fn settled(&mut self, at: u64, line: &Line) {
        // Ear 2 was late, or was not asked: the line settles by itself.
        let Some(ear2) = line.ear2.clone() else { return };
        let end = self.call.clock.steady(line.end_ms.expect("a finished line")) - START;
        let heard = line.heard.as_ref().expect("a finished line");
        let facts = line.facts.iter().map(|fact| {
            let begins = fact.state == State::Checking;
            self.begun.insert(fact.id.clone(), begins);
            // The answer of ear 2 starts the first try: `fact.checking` follows at once.
            Fact { in_translation: None, question: None, tries: Some(fact.tries.unwrap_or(0).max(begins.into())), ..fact.clone() }
        });
        let facts: Vec<Fact> = facts.collect();
        let facts = facts.into_iter().map(|fact| self.named(fact)).collect();
        let shown = Shown { corrected: false, stable: None, ..line.shown.clone() };
        let input = Settled { line_id: line.id.clone(), made_from: heard.text.clone(), shown, ears: line.ears, ear2: Some(ear2.clone()), facts };
        self.push(at.min(end + ear2.ms), Input::Settled(input));
    }

    fn fact(&mut self, at: u64, kind: &str, line: &Line, old: Option<&Line>, fact_id: &str, by: Option<&str>) {
        let (Some(old), Some(fact)) = (old, line.facts.iter().find(|fact| fact.id == fact_id)) else { return };
        if self.begun.remove(fact_id) == Some(true) && kind == "fact.checking" {
            return;
        }
        let waited = at - self.since.get(fact_id).copied().unwrap_or(at);
        let by_itself = by == Some("answer") || (waited >= 5_990 && matches!(kind, "fact.ask" | "fact.unsure" | "fact.not_checked"));
        if by_itself {
            return;
        }
        if by == Some("tap") {
            let reading = fact.readings.iter().position(|one| one.value == fact.value).unwrap_or(0);
            return self.command(at, "fact.pick", json!({"line_id": line.id, "fact_id": fact_id, "reading": reading}));
        }
        if by == Some("user") {
            *self.rounds.entry(fact_id.to_string()).or_insert(1) += 1;
            return self.command(at, "line.listen_again", json!({"line_id": line.id, "at": fact.in_shown}));
        }
        let place = old.facts.iter().find(|one| one.id == fact_id).map_or(fact.in_shown, |one| one.in_shown);
        let input = FactNews {
            line_id: line.id.clone(),
            made_from: old.shown.text.clone(),
            fact: self.named(Fact { in_shown: place, in_translation: None, question: None, ..fact.clone() }),
            words: (line.shown.text != old.shown.text && kind != "fact.ask").then(|| instead(&old.shown.text, place, &line.shown.text)),
            round: self.rounds.get(fact_id).copied().unwrap_or(1),
            by: match by {
                Some("ears") => By::Ears,
                Some("ear2") => By::Ear2,
                _ => By::ListenAgain,
            },
            vote: false,
        };
        self.push(at, Input::Fact(input));
    }

    /// A translation of these words has come. "A or B?" is written by the keeper, in both languages.
    fn translation(&mut self, at: u64, kind: &str, line: &Line, old: Option<&Line>) {
        let settled =
            |line: &Line| line.translation.as_ref().filter(|translation| translation.state == TranslationState::Settled).map(|t| t.text.clone());
        let Some(text) =
            settled(line).filter(|text| !matches!(kind, "line.words" | "line.final" | "fact.ask") && old.and_then(settled).as_ref() != Some(text))
        else {
            return;
        };
        let after = if kind == "line.translation" { 0 } else { TRANSLATES_MS };
        self.push(at + after, Input::Translation(Translated { line_id: line.id.clone(), made_from: line.shown.text.clone(), text, again: None, by: None, every_line: false, stands_in: false, more: false }));
    }
}

fn proofs_of(deal: &Agreed) -> impl Iterator<Item = &Proof> {
    deal.items.iter().flat_map(|item| {
        let deal = item.deal.iter().flat_map(|deal| &deal.proof);
        deal.chain(item.offer.iter().flat_map(|offer| &offer.proof))
    })
}

/// The words that stand at a place of the old text in the new one.
fn instead(old: &str, place: [usize; 2], new: &str) -> String {
    let units = Units::new(old);
    let (start, end) = (units.before(place[0]).unwrap_or_default(), units.after(place[1]).unwrap_or_default());
    let rest = new.strip_prefix(start.trim_end()).unwrap_or(new);
    rest.strip_suffix(end.trim_start()).unwrap_or(rest).trim().to_string()
}

pub fn words_of(line: &Line) -> Words {
    let (fixed, moving) = split(&line.shown.text, line.shown.stable.unwrap_or(0));
    let live = line.translation.as_ref().map(|translation| {
        let (fixed, moving) = split(&translation.text, translation.stable.unwrap_or(0));
        Live { fixed, moving }
    });
    Words {
        side: line.side,
        ear_line: ear_line(&line.id),
        start_ms: line.start_ms,
        until_ms: None,
        fixed,
        moving,
        lang: line.lang.clone(),
        dialect: line.dialect.clone(),
        speaker: line.speaker.clone(),
        translation: live,
        ear1: None,
    }
}

/// The words of a finished line with their times: those of a fact share its sound, the others stand between them by their
/// length. Ear 1 is sure of all but the words at `unsure`.
pub fn heard_words(text: &str, (start_ms, end_ms): (u64, u64), facts: &[Fact], unsure: &[Heard]) -> Vec<HeardWord> {
    let all = words(text);
    let whole = Units::new(text).len().max(1) as u64;
    let inside = |place: Heard, [from, to]: Heard| place[0] < to && from < place[1];
    let guess = |unit: usize| start_ms + (end_ms - start_ms) * unit as u64 / whole;
    let list = all.iter().map(|(word, place)| {
        let fact = facts.iter().find(|fact| fact.in_heard.is_some_and(|heard| inside(*place, heard)));
        let (from, to) = match fact.and_then(|fact| Some((fact.in_heard?, fact.sound?))) {
            Some((heard, sound)) => {
                let size = (heard[1] - heard[0]) as u64;
                let at = |unit: usize| sound[0] + (sound[1] - sound[0]) * (unit.clamp(heard[0], heard[1]) - heard[0]) as u64 / size;
                (at(place[0]), at(place[1]))
            }
            None => (guess(place[0]), guess(place[1])),
        };
        let conf = if unsure.iter().any(|heard| inside(*place, *heard)) { NOT_SURE - 0.25 } else { 0.97 };
        (word.clone(), from, to, conf)
    });
    // In order, inside the line, and never empty.
    let mut last = start_ms;
    let fitted = list.map(|(text, from, to, conf)| {
        let from = from.clamp(last, end_ms.saturating_sub(1).max(last));
        let to = to.clamp(from + 1, end_ms.max(from + 1));
        last = to.min(end_ms);
        HeardWord { text, start_ms: Some(from), end_ms: Some(to), conf: Some(conf) }
    });
    fitted.collect()
}

/// Ear 1's own number of a line. It leaves room between two of them, for a line that ear 1 begins once more.
pub fn ear_line(id: &str) -> u64 {
    id.rsplit_once('-').and_then(|(_, n)| n.parse::<u64>().ok()).expect("the number of a line") * EAR_LINES
}

pub const EAR_LINES: u64 = 10;

/// Whether the call has already ended with this input.
pub fn ends(input: &Input) -> bool {
    matches!(input, Input::Call(fields) if fields.get("state").and_then(|state| Moment::deserialize(state).ok()) == Some(Moment::Ended))
}
