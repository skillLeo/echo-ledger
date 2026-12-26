//! A small call for the tests: lines made of words, with the facts the shared reader finds in them, and simple checks that
//! say which topic a value belongs to. Invented people and sentences only.
#![allow(dead_code)]

use std::collections::{BTreeMap, HashSet};

use madad_agreed::{Deals, FilePoint, KnownPoint, News, Now, Out, Said};
use madad_core::key_facts::{Fact as Core, answer, read};
use madad_core::text::fold;
use madad_record::record::*;
use serde_json::{Value, json};

pub fn from<T: serde::de::DeserializeOwned>(value: Value) -> T {
    serde_json::from_value(value).expect("a value of this type")
}

/// id, English, Arabic, Urdu.
pub const TOPICS: [(&str, &str, &str, &str); 5] = [
    ("t-website", "Website", "الموقع", "ویب سائٹ"),
    ("t-app", "Mobile app", "التطبيق", "ایپ"),
    (
        "t-first-payment",
        "First payment",
        "الدفعة الأولى",
        "پہلی ادائیگی",
    ),
    ("t-go-live", "Go live", "الإطلاق", "لائیو"),
    ("t-care", "Care plan", "الصيانة", "دیکھ بھال"),
];

pub fn topic(id: &str) -> Topic {
    let (id, en, ar, ur) = TOPICS
        .into_iter()
        .find(|topic| topic.0 == id)
        .expect("a topic");
    from(json!({"id": id, "names": {"en": en, "ar": ar, "ur": ur}}))
}

pub fn text_value(en: &str) -> Worth {
    let (ar, ur) = match en {
        "Separate price" => ("سعر منفصل", "الگ قیمت"),
        "Included" => ("مشمول", "شامل"),
        "Cancelled" => ("ملغي", "منسوخ"),
        _ => ("غير مشمول", "شامل نہیں"),
    };
    from(json!({"kind": "text", "names": {"en": en, "ar": ar, "ur": ur}}))
}

/// How well a line was heard.
#[derive(Clone, Copy)]
pub struct Hearing {
    pub state: State,
    pub ears: u32,
}

pub const WELL: Hearing = Hearing {
    state: State::Clear,
    ears: 2,
};

/// The facts of a line as the contract has them.
pub fn facts(id: &str, text: &str, lang: &str, at: [u64; 2], hearing: Hearing) -> Vec<Fact> {
    let units: Vec<usize> = std::iter::once(0)
        .chain(text.chars().scan(0, |sum, c| {
            *sum += c.len_utf16();
            Some(*sum)
        }))
        .collect();
    let count = units.len() as u64 - 1;
    let value_of = |fact: &Core| match fact.kind.as_str() {
        "time" => match &fact.unit {
            Some(half) => json!({"min": fact.value.num(), "half": half}),
            None => json!({"min": fact.value.num()}),
        },
        "date" => {
            let words = fact.value.as_str().unwrap_or_default().to_string();
            let mut parts = words
                .split('-')
                .map(|part| part.parse::<u32>().unwrap_or(0));
            let mut out = json!({"day": parts.next()});
            if let Some(month) = parts.next() {
                out["month"] = json!(month);
            }
            if let Some(year) = fact.unit.as_ref().and_then(|year| year.parse::<i64>().ok()) {
                out["year"] = json!(year);
            }
            out
        }
        _ => fact
            .value
            .num()
            .map_or_else(|| json!(fact.value.as_str()), |number| json!(number)),
    };
    let mut out: Vec<Value> = Vec::new();
    let mut push = |kind: &str,
                    value: Value,
                    [unit, per]: [Option<&str>; 2],
                    soft: bool,
                    chars: [usize; 2]| {
        let sound = chars.map(|c| at[0] + (at[1] - at[0]) * c as u64 / count.max(1));
        let mut fact = json!({
            "id": format!("{id}/f{}", out.len() + 1), "kind": kind, "value": value, "state": hearing.state,
            "ears": hearing.ears, "in_shown": chars.map(|c| units[c]), "sound": sound, "soft": soft,
        });
        if let Some(unit) = unit {
            fact["unit"] = json!(unit);
        }
        if let Some(per) = per {
            fact["per"] = json!(per);
        }
        out.push(fact);
    };
    if let Some(answer) = answer(text, Some(lang)) {
        push(
            "yesno",
            json!(answer),
            [None, None],
            false,
            [0, units.len() - 1],
        );
    }
    for fact in read(text, Some(lang)) {
        let unit = fact
            .unit
            .as_deref()
            .filter(|_| !matches!(fact.kind.as_str(), "time" | "date"));
        push(
            &fact.kind,
            value_of(&fact),
            [unit, fact.per.as_deref()],
            fact.soft,
            [fact.start as usize, fact.end as usize],
        );
    }
    out.into_iter().map(from).collect()
}

pub fn line(id: &str, side: Side, at: [u64; 2], text: &str, lang: &str, hearing: Hearing) -> Line {
    let mut line: Line = from(json!({
        "id": id, "side": side, "n": 1, "rev": 1, "state": hearing.state, "start_ms": at[0], "end_ms": at[1],
        "lang": lang, "ears": hearing.ears, "shown": {"text": text, "from": "ear1"}, "facts": [],
    }));
    line.facts = facts(id, text, lang, at, hearing);
    line
}

/// The points to read with their values, and the ids of those that stay out.
pub type ReadOut = (Vec<(String, Worth)>, Vec<String>);

/// What stands in the deal of the last message, short: "website 5000", and the state.
#[derive(Default)]
pub struct Seen {
    pub deals: Vec<Agreed>,
    /// Beside the last of them: which points were agreed here, which topics before, and which points the readers keep.
    pub here: Vec<String>,
    pub before: Vec<String>,
    /// The version and the yes of each of these topics.
    pub before_of: Vec<(u32, String)>,
    pub keeps: Vec<String>,
    pub cards: Vec<Card>,
    /// The green card that is out.
    pub green: Option<String>,
    pub read_backs: Vec<ReadOut>,
    pub nothing: usize,
    pub whose: usize,
}

impl Seen {
    pub fn take(&mut self, out: Vec<Out>) {
        for one in out {
            match one {
                Out::Changed(changed) => {
                    self.here = changed.made_here;
                    let of = |known: &KnownPoint| (known.version, known.yes.clone().unwrap_or_default());
                    self.before_of = changed.before.iter().map(of).collect();
                    self.before = changed.before.into_iter().map(|known| known.topic.id).collect();
                    self.keeps = changed.deal.keeps;
                    self.deals.push(changed.deal.item);
                }
                Out::Card(card) => {
                    assert!(self.green.is_none(), "a second green card while one is out");
                    self.green = Some(card.item.id.clone());
                    self.cards.push(card.item);
                }
                Out::Gone(away) => {
                    assert!(
                        self.green.take() == Some(away.id),
                        "a card left that was not out"
                    );
                }
                Out::ReadBack { points, left_out } => {
                    let points = points.into_iter().map(|p| (p.item_id, p.value)).collect();
                    self.read_backs.push((points, left_out));
                }
                Out::NothingToRead { .. } => self.nothing += 1,
                Out::WhoseCall => self.whose += 1,
            }
        }
        let is_agreed = self
            .deals
            .last()
            .is_some_and(|deal| deal.state == AgreedState::Agreed);
        assert!(
            is_agreed || self.green.is_none(),
            "a green card without an agreement"
        );
    }

    pub fn now(&self) -> Option<&Agreed> {
        self.deals.last()
    }
}

/// A call that is played line by line.
pub struct Call {
    pub deals: Deals,
    pub seen: Seen,
    pub state: CallState,
    pub lines: BTreeMap<String, Line>,
    /// Every value that the checks gave, and every line of them.
    pub values: Vec<Worth>,
    pub ms: u64,
    pub lang: String,
    /// The checks: a value belongs to the topic of its line, or to the one before.
    pub about: String,
    known: HashSet<String>,
    count: [u32; 2],
}

pub fn call_state(file: Option<&str>) -> CallState {
    let mut state = json!({
        "contract": "1.2.0", "state": "live", "captions": "on", "checks": "on", "wall": "2027-01-05T10:00:00+03:00",
        "level": "needed",
        "sides": {"me": {"lang": "ar", "name": "Omar"}, "them": {"lang": "en", "name": "James"}},
    });
    if let Some(file) = file {
        state["file_id"] = json!(file);
    }
    from(state)
}

impl Call {
    pub fn new(lang: &str) -> Self {
        Self::with_file(lang, Some("p_james"))
    }

    pub fn with_file(lang: &str, file: Option<&str>) -> Self {
        let mut call = Call {
            deals: Deals::new(),
            seen: Seen::default(),
            state: call_state(file),
            lines: BTreeMap::new(),
            values: Vec::new(),
            ms: 1_000,
            lang: lang.to_string(),
            about: "t-website".to_string(),
            known: HashSet::new(),
            count: [0, 0],
        };
        call.tell_state();
        call
    }

    pub fn act(&mut self, act: impl FnOnce(&mut Deals, Now) -> Vec<Out>) {
        let wall = wall(self.ms);
        let out = act(
            &mut self.deals,
            Now {
                ms: self.ms,
                wall: &wall,
            },
        );
        self.seen.take(out);
    }

    pub fn tell_state(&mut self) {
        let state = self.state.clone();
        self.act(|deals, now| deals.state(now, &state));
    }

    /// Whether a second ear hears their side.
    pub fn ear2(&self) -> bool {
        self.state.checks == Checks::On
    }

    pub fn file(&mut self, points: Vec<FilePoint>) {
        let pick = self.deals.pick();
        self.act(|deals, now| deals.file(now, pick, points));
    }

    pub fn next_id(&mut self, side: Side) -> String {
        let k = usize::from(side == Side::Them);
        self.count[k] += 1;
        format!("{}-{}", ["me", "them"][k], self.count[k])
    }

    /// Somebody says this, `wait` ms after everything before, for two seconds. Gives the id of the line.
    pub fn says(&mut self, side: Side, wait: i64, text: &str) -> String {
        let from = self.ms.saturating_add_signed(wait);
        let id = self.next_id(side);
        let lang = self.lang.clone();
        self.give(line(&id, side, [from, from + 2_000], text, &lang, WELL));
        id
    }

    pub fn them(&mut self, text: &str) -> String {
        self.says(Side::Them, 600, text)
    }

    pub fn me(&mut self, text: &str) -> String {
        self.says(Side::Me, 600, text)
    }

    /// A line comes, or comes again with other words. The checks read it when its values are settled.
    pub fn give(&mut self, line: Line) {
        self.ms = self.ms.max(line.end_ms.unwrap_or(line.start_ms));
        self.act(|deals, now| deals.line(now, &line));
        let news = self.check(&line);
        self.lines.insert(line.id.clone(), line);
        if !news.is_empty() {
            let pick = self.deals.pick();
            self.act(|deals, now| deals.said(now, pick, news));
        }
    }

    pub fn gone(&mut self, id: &str) {
        self.lines.remove(id);
        self.act(|deals, now| deals.line_gone(now, id));
        if self.known.remove(id) {
            let pick = self.deals.pick();
            self.act(|deals, now| deals.said(now, pick, vec![News::Unsaid(id.to_string())]));
        }
    }

    /// Very simple checks: every price, percent and date belongs to the topic that its line names, otherwise to the last
    /// one. "Can it be …?" asks.
    fn check(&mut self, line: &Line) -> Vec<News> {
        let mut out = Vec::new();
        if self.known.remove(&line.id) {
            out.push(News::Unsaid(line.id.clone()));
        }
        if line.state == State::Moving || line.echo || line.side == Side::Both {
            return out;
        }
        let lang = line.lang.as_deref().unwrap_or("en");
        // The topic that was named last in these words.
        let named = |words: &str| {
            let words = fold(words, lang);
            let last = |names: [&str; 3]| {
                names
                    .iter()
                    .filter_map(|name| words.rfind(&fold(name, lang)))
                    .max()
            };
            let all = TOPICS
                .iter()
                .filter_map(|(id, en, ar, ur)| Some((last([en, ar, ur])?, *id)));
            all.max().map(|(_, id)| id.to_string())
        };
        let units: Vec<u16> = line.shown.text.encode_utf16().collect();
        if let Some(id) = named(&line.shown.text) {
            self.about = id;
        }
        for fact in line.facts.iter().filter(|fact| fact.state == State::Clear) {
            if !matches!(
                fact.kind.as_str(),
                "amount" | "number" | "percent" | "date" | "time" | "duration"
            ) {
                continue;
            }
            let before =
                String::from_utf16_lossy(units.get(..fact.in_shown[1]).unwrap_or_default());
            let mut value = json!({"kind": fact.kind, "value": fact.value});
            if fact.kind == "number" {
                value["kind"] = json!("amount");
            }
            if value["kind"] == "amount" {
                value["unit"] = json!("SAR");
            } else if let Some(unit) = &fact.unit {
                value["unit"] = json!(unit);
            }
            let value: Worth = from(value);
            self.values.push(value.clone());
            out.push(News::Said(Said {
                line_id: line.id.clone(),
                fact_id: Some(fact.id.clone()),
                side: line.side,
                speaker: None,
                topic: topic(&named(&before).unwrap_or_else(|| self.about.clone())),
                value,
                asked: line.shown.text.starts_with("Can it"),
            }));
            self.known.insert(line.id.clone());
        }
        out
    }

    pub fn state_now(&self) -> AgreedState {
        self.seen.now().map_or(AgreedState::None, |deal| deal.state)
    }

    pub fn item(&self, topic: &str) -> Option<&AgreedItem> {
        self.seen
            .now()?
            .items
            .iter()
            .find(|item| item.topic.id == topic)
    }

    pub fn deal(&self, topic: &str) -> Option<f64> {
        self.item(topic)?
            .deal
            .as_ref()?
            .value
            .value
            .as_ref()?
            .as_f64()
    }

    pub fn offer(&self, topic: &str) -> Option<f64> {
        self.item(topic)?
            .offer
            .as_ref()?
            .value
            .value
            .as_ref()?
            .as_f64()
    }

    /// They say it, our user presses "Read back" and reads it.
    pub fn read_out(&mut self, text: &str) {
        self.them(text);
        self.act(|deals, now| deals.read_back(now));
        self.me(text);
        assert!(
            self.state_now() == AgreedState::WaitingThem,
            "the reading was not taken: {text}"
        );
    }
}

pub fn wall(ms: u64) -> String {
    let s = ms / 1000;
    format!(
        "2027-01-05T{:02}:{:02}:{:02}+03:00",
        10 + s / 3600,
        s / 60 % 60,
        s % 60
    )
}
