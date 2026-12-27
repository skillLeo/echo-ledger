//! What came out against the saved call: the same lines with the same last record, the same cards, sentences and deals in
//! the same order, each within 0.3 s. The list names ids, states and counts, never the words.

use std::collections::BTreeMap;
use std::fmt;

use madad_record::record::{Agreed, Card, Fact, Line, Proof, Say, State};
use serde::Deserialize;
use serde_json::Value;

use super::judge::{same, worth};
use super::reader::Reader;
use super::saved::{Envelope, START, Sent};

/// How far from the saved moment a message may come.
const NEAR_MS: u64 = 300;

pub struct Difference {
    /// The `seq` in the saved call, or 0.
    pub seq: u64,
    pub id: String,
    pub what: String,
    /// The contract leaves this open: it is worth knowing and breaks nothing.
    pub soft: bool,
}

impl fmt::Display for Difference {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{}saved seq {} · {} · {}", if self.soft { "(open) " } else { "" }, self.seq, self.id, self.what)
    }
}

/// Something a reader sees: when, in which message, about what.
struct Event<T> {
    at: u64,
    seq: u64,
    what: T,
}

/// A line with the moments of its life.
struct Life {
    line: Line,
    /// `line.final`, `line.settled`, `gone`, and `<fact> <state>`: the first time.
    moments: BTreeMap<String, (u64, u64)>,
}

#[derive(Default)]
struct Story {
    lines: BTreeMap<(u8, u64), Life>,
    cards: Vec<Event<Card>>,
    cards_gone: Vec<Event<(u8, String)>>,
    says: Vec<Event<Say>>,
    says_gone: Vec<Event<String>>,
    deals: Vec<Event<Agreed>>,
    states: Vec<Event<Value>>,
}

fn place_key(place: Option<[usize; 2]>) -> String {
    place.map_or("nowhere".into(), |[from, to]| format!("{from}-{to}"))
}

fn story(sent: &[Sent]) -> Story {
    let mut story = Story::default();
    let mut reader = Reader::default();
    for one in sent {
        let Some(message) = &one.message else { continue };
        let (at, seq) = (one.steady_ms - START, message.seq);
        let Envelope { kind, data, .. } = message;
        let text = |field: &str| data[field].as_str().unwrap_or_default().to_string();
        match kind.as_str() {
            "call.state" => {
                let mut state = data.clone();
                state.as_object_mut().map(|fields| fields.remove("wall"));
                story.states.push(Event { at, seq, what: state });
            }
            "check.card" => story.cards.extend(Card::deserialize(&data["card"]).ok().map(|what| Event { at, seq, what })),
            "check.gone" => {
                let check = reader.card.as_ref().map_or(0, |card| card.check);
                story.cards_gone.push(Event { at, seq, what: (check, text("reason")) });
            }
            "say.text" => story.says.extend(Say::deserialize(data).ok().map(|what| Event { at, seq, what })),
            "say.gone" => story.says_gone.push(Event { at, seq, what: text("reason") }),
            "agreed.changed" => story.deals.extend(Agreed::deserialize(data).ok().map(|what| Event { at, seq, what })),
            "line.gone" => {
                let life = story.lines.values_mut().find(|life| life.line.id == data["line_id"].as_str().unwrap_or_default());
                life.map(|life| life.moments.insert("gone".into(), (at, seq)));
            }
            _ => {
                let Ok(line) = Line::deserialize(&data["line"]) else { continue };
                let key = (line.side as u8, line.start_ms);
                let life = story.lines.entry(key).or_insert_with(|| Life { line: line.clone(), moments: BTreeMap::new() });
                if matches!(kind.as_str(), "line.final" | "line.settled") {
                    life.moments.entry(kind.clone()).or_insert((at, seq));
                }
                if kind != "line.words" {
                    for fact in &line.facts {
                        life.moments.entry(format!("{} {:?}", place_key(fact.in_heard), fact.state)).or_insert((at, seq));
                    }
                }
                life.line = line;
            }
        }
        reader.take(message);
    }
    story
}

pub struct Compared {
    pub list: Vec<Difference>,
    pub lines: usize,
}

struct Pair<'a> {
    list: Vec<Difference>,
    /// Facts have a place in a translation.
    facts_read: bool,
    lines: &'a BTreeMap<String, String>,
}

/// `facts_read`: the keeper finds facts in a text by itself; without that no fact has a place in a translation.
pub fn compare(saved: &[Sent], out: &[Sent], facts_read: bool) -> Compared {
    let (want, got) = (story(saved), story(out));
    let ids = want.lines.iter().filter_map(|(key, life)| Some((life.line.id.clone(), got.lines.get(key)?.line.id.clone()))).collect();
    let mut pair = Pair { list: Vec::new(), facts_read, lines: &ids };
    for (key, life) in &want.lines {
        let id = &life.line.id;
        match got.lines.get(key) {
            None => pair.say(0, id, "never came"),
            Some(other) => pair.life(life, other),
        }
    }
    for (_, life) in got.lines.iter().filter(|(key, _)| !want.lines.contains_key(*key)) {
        pair.say(0, &life.line.id, "came, and is not in the saved call");
    }
    pair.events("card", &want.cards, &got.cards, |pair, seq, a, b| pair.card(seq, a, b));
    pair.events("check.gone", &want.cards_gone, &got.cards_gone, |pair, seq, a, b| {
        pair.when(a.0 == b.0, seq, "check.gone", &format!("is about check {}, not {}", b.0, a.0));
        pair.reason(seq, "check.gone", &a.1, &b.1);
    });
    pair.events("say", &want.says, &got.says, |pair, seq, a, b| {
        let parts = [
            (a.id == b.id && a.purpose == b.purpose, "its id or its purpose"),
            (a.text == b.text && a.meaning == b.meaning && a.note == b.note && a.lang == b.lang, "its words"),
            (a.card_id.is_some() == b.card_id.is_some(), "its card"),
            (pair.line_id(&a.why.line_id) == b.why.line_id && a.file_id == b.file_id, "its reason or its file"),
            (pair.proofs(&a.sources) == pair.own(&b.sources), "its sources"),
        ];
        for (_, part) in parts.into_iter().filter(|part| !part.0) {
            pair.say(seq, &a.id, &format!("{part} differ"));
        }
    });
    pair.events("say.gone", &want.says_gone, &got.says_gone, |pair, seq, a, b| pair.reason(seq, "say.gone", a, b));
    pair.events("agreed", &want.deals, &got.deals, |pair, seq, a, b| pair.deal(seq, a, b));
    pair.events("call.state", &want.states, &got.states, |pair, seq, a, b| {
        let fields: Vec<&String> =
            a.as_object().into_iter().flatten().filter(|(field, value)| b.get(*field) != Some(value)).map(|one| one.0).collect();
        pair.when(fields.is_empty(), seq, "call.state", &format!("{fields:?} differ"));
    });
    Compared { lines: want.lines.len(), list: pair.list }
}

impl Pair<'_> {
    fn say(&mut self, seq: u64, id: &str, what: &str) {
        self.list.push(Difference { seq, id: id.into(), what: what.into(), soft: false });
    }

    fn when(&mut self, fits: bool, seq: u64, id: &str, what: &str) {
        if !fits {
            self.say(seq, id, what);
        }
    }

    fn line_id(&self, id: &str) -> String {
        self.lines.get(id).cloned().unwrap_or_else(|| id.to_string())
    }

    fn near(&mut self, seq: u64, id: &str, what: &str, want: u64, got: u64) {
        if want.abs_diff(got) > NEAR_MS {
            let way = if got > want { "later" } else { "earlier" };
            self.say(seq, id, &format!("{what} came {} ms {way}", want.abs_diff(got)));
        }
    }

    /// Two lists of the same kind, one after the other.
    fn events<T>(&mut self, name: &str, want: &[Event<T>], got: &[Event<T>], mut each: impl FnMut(&mut Self, u64, &T, &T)) {
        if want.len() != got.len() {
            let seq = want.get(got.len()).map_or(0, |event| event.seq);
            self.say(seq, name, &format!("{} came, {} are in the saved call", got.len(), want.len()));
        }
        for (a, b) in want.iter().zip(got) {
            each(self, a.seq, &a.what, &b.what);
            let ends_the_call = name.ends_with(".gone") && a.at + 4_000 > want.last().map_or(0, |last| last.at) && b.at.abs_diff(a.at) < 4_000;
            if !ends_the_call {
                self.near(a.seq, &format!("{name} (came as seq {})", b.seq), "it", a.at, b.at);
            }
        }
    }

    /// The contract names a reason for everything that happens; which of two true ones is told is left open.
    fn reason(&mut self, seq: u64, id: &str, want: &str, got: &str) {
        if want != got {
            let soft = matches!((want, got), ("answered", "fact_changed") | ("fact_changed", "answered"));
            self.list.push(Difference { seq, id: id.into(), what: format!("goes for {got}, not for {want}"), soft });
        }
    }

    fn life(&mut self, want: &Life, got: &Life) {
        let id = want.line.id.clone();
        self.when(want.line.id == got.line.id, 0, &id, &format!("came as {}", got.line.id));
        for (name, (at, seq)) in &want.moments {
            // How long a fact is held or checked is not told in the last record: only its end counts.
            let passing = name.ends_with("Held") || name.ends_with("Checking");
            match got.moments.get(name) {
                Some(other) => {
                    let before = self.list.len();
                    self.near(*seq, &id, name, *at, other.0);
                    self.list[before..].iter_mut().for_each(|one| one.soft = passing);
                }
                None if passing => {}
                None => self.say(*seq, &id, &format!("{name} never came")),
            }
        }
        self.line(&want.line, &got.line);
    }

    fn line(&mut self, want: &Line, got: &Line) {
        let id = &want.id;
        let (a, b) = (want, got);
        let translation = |line: &Line| line.translation.as_ref().map(|one| (one.lang.clone(), one.state, one.doubt.len()));
        let words = |line: &Line| line.translation.as_ref().map(|one| one.text.clone());
        self.when(a.state == b.state, 0, id, &format!("ends {:?}, not {:?}", b.state, a.state));
        self.when(
            a.end_ms == b.end_ms && a.lang == b.lang && a.dialect == b.dialect && a.ears == b.ears,
            0,
            id,
            "end_ms, lang, dialect or ears differ",
        );
        self.when(a.heard == b.heard, 0, id, "heard differs");
        self.when(a.shown.text == b.shown.text, 0, id, "shown.text differs");
        self.when(a.shown.from == b.shown.from && a.shown.corrected == b.shown.corrected, 0, id, "shown.from or shown.corrected differs");
        self.when(words(a) == words(b), 0, id, "translation.text differs");
        self.when(translation(a) == translation(b), 0, id, "the state, the language or the doubts of the translation differ");
        self.when(a.facts.len() == b.facts.len(), 0, id, &format!("has {} facts, not {}", b.facts.len(), a.facts.len()));
        for fact in &a.facts {
            // A line that was taken back while it was spoken has only places in `shown`.
            let place = |one: &&Fact| {
                let (x, y) = one.in_heard.zip(fact.in_heard).unwrap_or((one.in_shown, fact.in_shown));
                x[0] < y[1] && y[0] < x[1]
            };
            let other = b.facts.iter().filter(place).find(|one| one.kind == fact.kind).or_else(|| b.facts.iter().find(place));
            match other {
                None => self.say(0, &fact.id, &format!("a {} {:?} is not there", fact.kind, fact.state)),
                Some(other) => self.fact(fact, other),
            }
        }
    }

    fn fact(&mut self, a: &Fact, b: &Fact) {
        let id = &a.id;
        // A fact that stood there while the line was spoken has used up a number, and the last record does not show it.
        if a.id != b.id {
            self.list.push(Difference { seq: 0, id: id.clone(), what: format!("came as {}", b.id), soft: true });
        }
        self.when(a.kind == b.kind, 0, id, &format!("is a {}, not a {}", b.kind, a.kind));
        self.when(a.state == b.state, 0, id, &format!("ends {:?}, not {:?}", b.state, a.state));
        self.when(same(worth(a), worth(b)), 0, id, "its value differs");
        self.when(a.unit == b.unit, 0, id, "its unit differs");
        self.when(
            a.ears == b.ears && a.tries == b.tries,
            0,
            id,
            &format!("ears {:?} and tries {:?}, not {:?} and {:?}", b.ears, b.tries, a.ears, a.tries),
        );
        self.when(a.in_shown == b.in_shown && a.in_heard == b.in_heard, 0, id, "its place in heard or shown differs");
        self.when(!self.facts_read || a.in_translation == b.in_translation, 0, id, "its place in the translation differs");
        self.when(a.readings.len() == b.readings.len(), 0, id, &format!("has {} readings, not {}", b.readings.len(), a.readings.len()));
        self.when((a.state == State::Ask) == b.question.is_some() || !self.facts_read, 0, id, "its question is missing, or one too many");
    }

    /// The proofs of the saved call with the ids of this one.
    fn proofs(&self, list: &[Proof]) -> Vec<Proof> {
        let mut list = list.to_vec();
        for proof in &mut list {
            if let Proof::ThisCall { line_id, fact_id, .. } = proof {
                *line_id = self.line_id(line_id);
                *fact_id = None;
            }
        }
        list
    }

    fn own(&self, list: &[Proof]) -> Vec<Proof> {
        let mut list = list.to_vec();
        for proof in &mut list {
            if let Proof::ThisCall { fact_id, .. } = proof {
                *fact_id = None;
            }
        }
        list
    }

    fn card(&mut self, seq: u64, a: &Card, b: &Card) {
        let of = |line: Option<&madad_record::record::Why>| line.map(|why| (why.line_id.clone(), why.fact_id.is_some()));
        let want = of(a.why.as_ref()).map(|(line, fact)| (self.line_id(&line), fact));
        let fits = a.check == b.check && a.title_key == b.title_key && a.level == b.level && a.private == b.private;
        self.when(fits, seq, &a.id, &format!("is of check {} {:?}, not {} {:?}", b.check, b.level, a.check, a.level));
        self.when(a.check == 7 || a.id == b.id, seq, &a.id, &format!("came as {}", b.id));
        self.when(want == of(b.why.as_ref()), seq, &a.id, "its reason differs");
        self.when(a.vars == b.vars && a.topic == b.topic && a.file_id == b.file_id, seq, &a.id, "its vars, topic or file differ");
        let (x, y) = (a.proof.as_deref().unwrap_or_default(), b.proof.as_deref().unwrap_or_default());
        self.when(self.proofs(x) == self.own(y), seq, &a.id, "its proof differs");
    }

    fn deal(&mut self, seq: u64, a: &Agreed, b: &Agreed) {
        self.when(
            a.state == b.state && a.agreed_at == b.agreed_at && a.file_id == b.file_id,
            seq,
            "agreed",
            &format!("is {:?}, not {:?}", b.state, a.state),
        );
        self.when(a.items.len() == b.items.len(), seq, "agreed", &format!("has {} items, not {}", b.items.len(), a.items.len()));
        for (x, y) in a.items.iter().zip(&b.items) {
            let offer = |item: &madad_record::record::AgreedItem| item.offer.as_ref().map(|offer| (offer.by, offer.state));
            let worths = |item: &madad_record::record::AgreedItem| {
                (item.deal.as_ref().map(|one| one.value.clone()), item.offer.as_ref().map(|one| one.value.clone()))
            };
            let fits = x.id == y.id && x.version == y.version && x.topic == y.topic && offer(x) == offer(y) && worths(x) == worths(y);
            self.when(fits, seq, &x.id, "its version, its deal or its offer differs");
        }
    }
}
