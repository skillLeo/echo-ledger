//! A card: what it says, and where that stands. The checks that need a proof cannot build a card without one: `Proofs` holds at
//! least one entry that opens, and nothing else can stand in its place.

use madad_record::input::{FromChecks, MadeFrom};
use madad_record::record::{Card, CardLevel, Names, Proof, Recording, Side, Topic, Why, Worth};
use serde::Serialize;
use serde_json::{Map, Value};

use crate::known::Known;
use crate::line::Seen;
use crate::value;

/// At least one proof that opens.
#[derive(Clone, PartialEq)]
pub(crate) struct Proofs(Vec<Proof>);

impl Proofs {
    /// Those of them that open. A rule of our user is none: it would tell that the rule exists.
    pub fn new(proofs: impl IntoIterator<Item = Proof>) -> Option<Self> {
        let open: Vec<Proof> = proofs.into_iter().filter(opens).collect();
        (!open.is_empty()).then_some(Proofs(open))
    }

    pub fn all(&self) -> &[Proof] {
        &self.0
    }

    /// The line of this call that the first of them quotes.
    pub fn first_line(&self) -> Option<&str> {
        self.0.iter().find_map(|proof| if let Proof::ThisCall { line_id, .. } = proof { Some(line_id.as_str()) } else { None })
    }

    pub fn and(mut self, more: &Proofs) -> Self {
        self.0.extend(more.0.iter().cloned());
        self
    }
}

fn opens(proof: &Proof) -> bool {
    let whole = |texts: &[&str]| texts.iter().all(|text| !text.trim().is_empty());
    match proof {
        Proof::ThisCall { quote, start_ms, end_ms, .. } => whole(&[quote]) && start_ms < end_ms,
        Proof::Call(Recording { recording_id, quote, start_ms, end_ms, .. }) | Proof::VoiceNote(Recording { recording_id, quote, start_ms, end_ms, .. }) => {
            whole(&[recording_id, quote]) && start_ms < end_ms
        }
        Proof::Document { file_id, name, quote, .. } => whole(&[file_id, name, quote]),
        Proof::Calendar { country, date, source, .. } => whole(&[country, date, source]),
        Proof::Web { url, quote, .. } => whole(&[url, quote]),
        Proof::User { text, .. } => whole(&[text]),
        Proof::Rule { .. } | Proof::Unknown => false,
    }
}

/// What a check found in a line. Every kind of card has exactly the `vars` of section 6.1 of the contract.
#[derive(Clone, PartialEq)]
pub(crate) struct Finding {
    pub topic: Option<Topic>,
    /// The fact of the line it comes from. `None`: the whole line.
    pub fact_id: Option<String>,
    pub what: What,
}

#[derive(Clone, PartialEq)]
pub(crate) enum What {
    /// 1: the deal changed.
    Deal { agreed: Worth, now: Worth, agreed_for: Vec<Topic>, now_for: Vec<Topic>, proof: Proofs },
    /// 2: something else than a few minutes ago.
    SameCall { before: Worth, now: Worth, proof: Proofs },
    /// 3: extra work inside a price. A gift of theirs is none: nobody is shown its card, and it only ends the one before it.
    Extra { part: Topic, own_price: Option<Worth>, is_a_gift: bool, proof: Proofs },
    /// 4: that day is a day off.
    DayOff(DayOff, Proofs),
    /// 5: a promise that was not kept.
    Promise { by: Side, what: Names, due: String, new_due: Option<String>, times: Option<u32>, proof: Proofs },
    /// 6: our user's own rule. Always private.
    YourRule { op: &'static str, limit: Option<Worth>, now: Worth, rule_id: String, text: String },
    /// 8: words the other side may not know. It needs no proof, but may have one.
    OtherWords { said: String, clock: Option<Clock>, number: Option<Value>, proof: Option<Proofs> },
}

#[derive(Clone, PartialEq, Serialize)]
pub(crate) struct DayOff {
    /// `2027-01-15`, as every date here.
    pub date: String,
    pub country: String,
    /// `weekend` or `holiday`.
    pub reason: &'static str,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub holiday: Option<Names>,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub expected: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub better: Option<String>,
    /// Seven days from Monday on, or none.
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub days: Vec<Day>,
}

#[derive(Clone, PartialEq, Serialize)]
pub(crate) struct Day {
    pub date: String,
    /// At least one side does not work on it.
    pub off: bool,
}

#[derive(Clone, PartialEq, Serialize)]
pub(crate) struct Clock {
    pub me: CityTime,
    pub them: CityTime,
}

#[derive(Clone, PartialEq, Serialize)]
pub(crate) struct CityTime {
    pub city: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub date: Option<String>,
    pub time: String,
}

fn put(vars: &mut Map<String, Value>, name: &str, value: impl Serialize) {
    match serde_json::to_value(value) {
        Ok(Value::Null) | Err(_) => {}
        Ok(value) => {
            vars.insert(name.into(), value);
        }
    }
}

impl What {
    pub fn check(&self) -> u8 {
        match self {
            What::Deal { .. } => 1,
            What::SameCall { .. } => 2,
            What::Extra { .. } => 3,
            What::DayOff(..) => 4,
            What::Promise { .. } => 5,
            What::YourRule { .. } => 6,
            What::OtherWords { .. } => 8,
        }
    }

    /// The value that the line says.
    pub fn now(&self) -> Option<&Worth> {
        match self {
            What::Deal { now, .. } | What::SameCall { now, .. } | What::YourRule { now, .. } => Some(now),
            _ => None,
        }
    }

    /// The value of before, that both sides know.
    pub fn before(&self) -> Option<&Worth> {
        match self {
            What::Deal { agreed, .. } => Some(agreed),
            What::SameCall { before, .. } => Some(before),
            _ => None,
        }
    }

    /// Another value than before for the same thing: in the file, or earlier in this call.
    pub fn is_a_value_before(&self) -> bool {
        matches!(self, What::Deal { .. } | What::SameCall { .. })
    }

    fn title_key(&self) -> &'static str {
        match self {
            What::Deal { agreed, .. } if agreed.kind == "amount" => "check.price_changed",
            What::Deal { .. } => "check.deal_changed",
            What::SameCall { .. } => "check.changed_in_call",
            What::Extra { .. } => "check.extra_work",
            What::DayOff(..) => "check.day_off",
            What::Promise { .. } => "check.promise",
            What::YourRule { .. } => "check.your_rule",
            What::OtherWords { .. } => "check.other_words",
        }
    }

    fn vars(&self) -> Map<String, Value> {
        let mut vars = Map::new();
        match self {
            What::Deal { agreed, now, agreed_for, now_for, .. } => {
                put(&mut vars, "agreed", agreed);
                put(&mut vars, "now", now);
                put(&mut vars, "agreed_for", Some(agreed_for).filter(|topics| !topics.is_empty()));
                put(&mut vars, "now_for", Some(now_for).filter(|topics| !topics.is_empty()));
                // Between two prices for two things there is none.
                put(&mut vars, "difference", value::difference(agreed, now).filter(|_| agreed_for == now_for));
            }
            What::SameCall { before, now, .. } => {
                put(&mut vars, "before", before);
                put(&mut vars, "now", now);
            }
            What::Extra { part, own_price, .. } => {
                put(&mut vars, "part", part);
                put(&mut vars, "own_price", own_price);
            }
            What::DayOff(day, _) => {
                if let Ok(Value::Object(day)) = serde_json::to_value(day) {
                    vars = day;
                }
            }
            What::Promise { by, what, due, new_due, times, .. } => {
                put(&mut vars, "by", by);
                put(&mut vars, "what", what);
                put(&mut vars, "due", due);
                put(&mut vars, "new_due", new_due);
                put(&mut vars, "times", times);
            }
            What::YourRule { op, limit, now, .. } => {
                put(&mut vars, "op", op);
                put(&mut vars, "limit", limit);
                put(&mut vars, "now", now);
            }
            What::OtherWords { said, clock, number, .. } => {
                put(&mut vars, "said", said);
                put(&mut vars, "clock", clock);
                put(&mut vars, "number", number);
            }
        }
        vars
    }

    fn proof(&self) -> Option<Vec<Proof>> {
        match self {
            What::Deal { proof, .. } | What::SameCall { proof, .. } | What::Extra { proof, .. } | What::DayOff(_, proof) | What::Promise { proof, .. } => Some(proof.0.clone()),
            What::YourRule { rule_id, text, .. } => Some(vec![Proof::Rule { rule_id: rule_id.clone(), text: text.clone() }]),
            What::OtherWords { proof, .. } => proof.as_ref().map(|proof| proof.0.clone()),
        }
    }
}

impl Finding {
    /// Only our user sees it, on his own screen.
    pub fn is_private(&self) -> bool {
        matches!(self.what, What::YourRule { .. })
    }

    /// The facts of this call it stands on.
    pub fn facts(&self) -> Vec<String> {
        let of_proof = |proof: &Proof| if let Proof::ThisCall { fact_id, .. } = proof { fact_id.clone() } else { None };
        self.fact_id.iter().cloned().chain(self.what.proof().iter().flatten().filter_map(of_proof)).collect()
    }

    /// Whether it is about this topic, alone or together with others.
    pub fn is_about(&self, topic: &str) -> bool {
        let others: &[Topic] = match &self.what {
            What::Deal { agreed_for, .. } => agreed_for,
            What::Extra { part, .. } => std::slice::from_ref(part),
            _ => &[],
        };
        self.topic.iter().chain(others).any(|known| known.id == topic)
    }

    /// The lines of this call it stands on: the one it comes from, and those of its proof.
    pub fn stands_on(&self, seen: &Seen) -> Vec<String> {
        let mut lines = vec![seen.line.id.clone()];
        for proof in self.what.proof().into_iter().flatten() {
            if let Proof::ThisCall { line_id, .. } = proof
                && !lines.contains(&line_id)
            {
                lines.push(line_id);
            }
        }
        lines
    }

    /// The card, with the open file and the exact text of every line it stands on. `None`: one of these lines is gone.
    pub fn card(&self, id: &str, seen: &Seen, known: &Known) -> Option<FromChecks<Card>> {
        let text_of = |id: String| {
            let line = if id == seen.line.id { seen } else { known.line(&id)? };
            Some(MadeFrom { line_id: id, text: line.line.shown.text.clone() })
        };
        Some(FromChecks {
            made_from: self.stands_on(seen).into_iter().map(text_of).collect::<Option<_>>()?,
            item: Card {
                id: id.into(),
                check: self.what.check(),
                level: if self.what.check() == 8 { CardLevel::Teal } else { CardLevel::Amber },
                title_key: self.what.title_key().into(),
                topic: self.topic.clone(),
                vars: Some(self.what.vars()),
                proof: self.what.proof(),
                private: self.is_private(),
                file_id: known.file_id().map(str::to_string),
                why: Some(Why { line_id: seen.line.id.clone(), fact_id: self.fact_id.clone() }),
                since_ms: None,
            },
        })
    }
}

/// The card of the rule and the card of the same number that is another one than before, as one card. It is the private one of the
/// rule. Its second line is the earlier value: everything that check 1 or 2 says, and their proof behind the rule.
pub(crate) fn together(rule: FromChecks<Card>, price: FromChecks<Card>) -> FromChecks<Card> {
    let mut one = rule;
    let vars = one.item.vars.get_or_insert_default();
    for (name, value) in price.item.vars.into_iter().flatten() {
        vars.entry(name).or_insert(value);
    }
    one.item.proof.get_or_insert_default().extend(price.item.proof.into_iter().flatten());
    for from in price.made_from {
        if one.made_from.iter().all(|known| known.line_id != from.line_id) {
            one.made_from.push(from);
        }
    }
    one
}
