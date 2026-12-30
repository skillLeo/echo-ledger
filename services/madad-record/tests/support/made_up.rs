//! Small made-up calls: a few sentences in English, Arabic and Urdu with one or two facts, each said in two ways that an
//! ear mixes up. `Talk` writes them as inputs; `any` makes one from a seed. All words are invented.

use std::collections::BTreeMap;

use madad_record::input::{
    Away, By, Command, End, FactNews, FromChecks, FromDeal, Input, Live, MadeFrom, Name, NotHeardAgain, NotTranslated, Reason, Relay as Link, Settled, WhyNot,
    Words,
};
use madad_record::output::Job;
use madad_record::record::{
    Agreed, AgreedState, Card, Deal, Ear, Ear2, Fact, Line, Moment, OfferState, Reading, Say, Shown, Side, State, TranslationState,
};
use serde_json::{Map, Value, json};

use super::random::Random;
use super::reader::Reader;
use super::run::{Begin, Fed, Relay};
use super::saved::{Envelope, a_state};
use super::text::{find, len};
use super::unplay::{Ids, Script, ear_line, heard_words};

pub const LANGS: [&str; 3] = ["en", "ar", "ur"];

/// Sentences with the places of their facts.
const SENTENCES: &[[&str; 3]] = &[
    ["I think we said {} the last time.", "أظن أننا قلنا {} في المرة السابقة.", "میرا خیال ہے ہم نے پچھلی بار {} کہا تھا۔"],
    ["So it is {} for all of it, right?", "إذن {} لكل ذلك، صحيح؟", "تو سب کے لیے {} ہے، ٹھیک ہے نا؟"],
    ["Please write {} in the plan today.", "اكتب {} في الخطة من فضلك.", "براہ کرم منصوبے میں {} لکھ دیں۔"],
    ["We start with {} and end with {} if that suits you.", "نبدأ مع {} وننتهي مع {} إذا ناسبك ذلك.", "ہم {} سے شروع کریں گے اور {} پر ختم کریں گے۔"],
    ["Good morning, thank you for the call.", "صباح الخير، شكرًا على الاتصال.", "صبح بخیر، کال کے لیے شکریہ۔"],
    ["Let me look at the page for a moment.", "دعني أنظر إلى الصفحة لحظة.", "مجھے ایک لمحہ صفحہ دیکھنے دیں۔"],
    ["{}.", "{}.", "{}۔"],
];

struct Way {
    value: &'static str,
    words: [&'static str; 3],
}

struct Piece {
    kind: &'static str,
    unit: Option<&'static str>,
    ways: [Way; 2],
}

const fn way(value: &'static str, words: [&'static str; 3]) -> Way {
    Way { value, words }
}

/// What an ear mixes up. The values are JSON.
const PIECES: &[Piece] = &[
    Piece { kind: "percent", unit: None, ways: [way("50", ["fifty percent", "50%", "50%"]), way("15", ["fifteen percent", "15%", "15%"])] },
    Piece {
        kind: "amount",
        unit: Some("riyal"),
        ways: [way("9000", ["9,000 riyals", "9,000 ريال", "9,000 ریال"]), way("7000", ["7,000 riyals", "7,000 ريال", "7,000 ریال"])],
    },
    Piece {
        kind: "number", unit: None, ways: [way("30", ["thirty", "ثلاثين", "تیس"]), way("13", ["thirteen", "ثلاثة عشر", "تیرہ"])]
    },
    Piece {
        kind: "weekday", unit: None, ways: [way("\"sunday\"", ["Sunday", "الأحد", "اتوار"]), way("\"monday\"", ["Monday", "الاثنين", "پیر"])]
    },
    Piece {
        kind: "time",
        unit: None,
        ways: [
            way("{\"min\":180}", ["three o’clock", "الساعة الثالثة", "تین بجے"]),
            way("{\"min\":480}", ["eight o’clock", "الساعة الثامنة", "آٹھ بجے"]),
        ],
    },
    Piece { kind: "yesno", unit: None, ways: [way("\"yes\"", ["yes", "نعم", "جی ہاں"]), way("\"no\"", ["no", "لا", "نہیں"])] },
    Piece {
        kind: "not",
        unit: None,
        ways: [way("\"not\"", ["we can’t", "لا نستطيع", "ہم نہیں کر سکتے"]), way("null", ["we can", "نستطيع", "ہم کر سکتے"])],
    },
    Piece {
        kind: "name", unit: None, ways: [way("\"Khalid\"", ["Khalid", "خالد", "خالد"]), way("\"Walid\"", ["Walid", "وليد", "ولید"])]
    },
    Piece {
        kind: "word",
        unit: None,
        ways: [way("\"partner\"", ["partner", "شريكي", "ساتھی"]), way("\"partners\"", ["partners", "شركائي", "ساتھیوں"])],
    },
    Piece {
        kind: "event",
        unit: None,
        ways: [
            way("\"q1\"", ["the first quarter", "الربع الأول", "پہلی سہ ماہی"]),
            way("\"q3\"", ["the third quarter", "الربع الثالث", "تیسری سہ ماہی"]),
        ],
    },
];

fn index(lang: &str) -> usize {
    LANGS.iter().position(|one| *one == lang).unwrap_or(0)
}

/// Which facts a sentence holds, and how ear 1 wrote each: 0 the right way, 1 the other one.
pub type Uses = Vec<(usize, usize)>;

pub fn sentences() -> usize {
    SENTENCES.len()
}

/// How many facts a sentence has.
pub fn holes(sentence: usize) -> usize {
    SENTENCES[sentence][0].matches("{}").count()
}

pub fn kinds() -> usize {
    PIECES.len()
}

/// The number of a kind of fact in the list.
pub fn kind(name: &str) -> usize {
    PIECES.iter().position(|piece| piece.kind == name).expect("a kind of the list")
}

fn write(sentence: usize, uses: &Uses, lang: &str) -> String {
    let mut text = SENTENCES[sentence][index(lang)].to_string();
    for (piece, way) in uses {
        text = text.replacen("{}", PIECES[*piece].ways[*way].words[index(lang)], 1);
    }
    text
}

/// A line of a made-up call.
#[derive(Clone)]
pub struct Said {
    pub id: String,
    pub side: Side,
    pub start_ms: u64,
    pub end_ms: u64,
    pub lang: String,
    pub text: String,
    sentence: usize,
    pub uses: Uses,
}

impl Said {
    fn place(&self, k: usize, text: &str, uses: &Uses) -> [usize; 2] {
        let mut from = 0;
        for (i, (piece, way)) in uses.iter().enumerate() {
            let place = find(text, PIECES[*piece].ways[*way].words[index(&self.lang)], from).expect("the fact stands in its sentence");
            if i == k {
                return place;
            }
            from = place[1];
        }
        unreachable!("the sentence has this fact")
    }

    /// Fact `k` with the votes for its two ways, in the text where the facts stand as `uses` says.
    fn fact(&self, k: usize, state: State, tries: u32, votes: [u32; 2], is: usize, uses: &Uses) -> Fact {
        let (piece, first) = (&PIECES[self.uses[k].0], self.uses[k].1);
        let text = write(self.sentence, uses, &self.lang);
        let reading = |way: usize| Reading {
            value: Some(serde_json::from_str(piece.ways[way].value).expect("a value")),
            unit: piece.unit.map(str::to_string),
            kind: None,
            text: piece.ways[way].words[index(&self.lang)].to_string(),
            ears: votes[way],
        };
        let place = self.place(k, &self.text, &self.uses);
        let units = len(&self.text) as u64;
        let sound = |unit: usize| self.start_ms + (self.end_ms - self.start_ms) * unit as u64 / units;
        // A lost "not": it does not stand where one ear heard nothing of it.
        let absent = |way: usize| piece.ways[way].value == "null" && piece.ways[is].value != "null";
        let missing = [("heard", first), ("shown", uses[k].1)];
        Fact {
            id: format!("{}/f{}", self.id, k + 1),
            kind: piece.kind.into(),
            value: reading(is).value,
            unit: reading(is).unit,
            per: None,
            range: None,
            soft: false,
            two_meanings: Vec::new(),
            also: Vec::new(),
            name_id: None,
            state,
            ears: Some(votes[is]),
            tries: Some(tries),
            in_heard: Some(place),
            in_shown: self.place(k, &text, uses),
            in_translation: None,
            missing: missing.iter().filter(|(_, way)| absent(*way)).map(|(text, _)| text.to_string()).collect(),
            sound: Some([sound(place[0]), sound(place[1])]),
            readings: [first, 1 - first].into_iter().filter(|way| votes[*way] > 0).map(reading).collect(),
            question: None,
        }
    }
}

/// What ear 2 says about a fact.
#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Ear2Says {
    Same,
    /// The same, but ear 1 was not sure: one more quiet check.
    Quiet,
    Other,
}

/// How a doubt goes on.
#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Ends {
    /// Clear with this way.
    With(usize),
    Open,
    /// Nobody answers any more.
    Never,
}

pub struct Talk {
    me: String,
    them: String,
    pub moves: Vec<Fed>,
    pub ids: Ids,
    count: BTreeMap<u8, u32>,
    pub translations: BTreeMap<String, String>,
}

impl Talk {
    pub fn new(me: &str, them: &str) -> Self {
        let names = [["Khalid", "خالد"], ["Walid", "وليد"]];
        let name = |(k, forms): (usize, &[&str; 2])| Name {
            id: format!("n{}", k + 1),
            kind: Some("person".into()),
            forms: forms.map(String::from).to_vec(),
        };
        let names = names.iter().enumerate().map(name).collect();
        let moves = vec![Fed::new(0, Input::Relay(Link::On)), Fed::new(0, Input::Names(names))];
        Talk { me: me.into(), them: them.into(), moves, ids: Ids::default(), count: BTreeMap::new(), translations: BTreeMap::new() }
    }

    pub fn put(&mut self, at: u64, input: Input) {
        self.moves.push(Fed::new(at, input));
    }

    fn langs(&self, side: Side) -> (String, String) {
        if side == Side::Me { (self.me.clone(), self.them.clone()) } else { (self.them.clone(), self.me.clone()) }
    }

    /// Ear 1 writes a sentence word after word. `word_ms`: the time for one word. `live`: with its own translation.
    pub fn say(&mut self, side: Side, start_ms: u64, sentence: usize, uses: Uses, word_ms: u64, live: bool) -> Said {
        let (lang, to) = self.langs(side);
        let n = self.count.entry(side as u8).or_insert(0);
        *n += 1;
        let name = match side {
            Side::Me => "me",
            Side::Them => "them",
            Side::Both | Side::Unknown => "both",
        };
        let text = write(sentence, &uses, &lang);
        let other = write(sentence, &uses, &to);
        let (all, translated): (Vec<String>, Vec<String>) =
            (text.split_whitespace().map(String::from).collect(), other.split_whitespace().map(String::from).collect());
        let end_ms = start_ms + word_ms * all.len() as u64;
        let said = Said { id: format!("{name}-{n}"), side, start_ms, end_ms, lang: lang.clone(), text: text.clone(), sentence, uses };
        for k in 1..=all.len() {
            // The last two words may still change; the last one often looks shorter for a moment.
            let firm = k.saturating_sub(2);
            let mut moving = all[firm..k].to_vec();
            if k % 3 == 0
                && let Some(last) = moving.last_mut().filter(|last| last.chars().count() > 3)
            {
                last.pop();
            }
            let grown = translated.len() * k.saturating_sub(1) / all.len();
            let translation = live.then(|| {
                let firm = grown.saturating_sub(2);
                Live { fixed: translated[..firm].to_vec(), moving: translated[firm..grown].to_vec() }
            });
            let words = Words {
                side,
                ear_line: ear_line(&said.id),
                start_ms,
                // An ear that knows where its words end on one side, and one that does not on the other.
                until_ms: (side == Side::Me).then_some(start_ms + word_ms * k as u64),
                fixed: all[..firm].to_vec(),
                moving,
                lang: Some(lang.clone()),
                dialect: None,
                speaker: None,
                translation,
                ear1: None,
            };
            self.put(start_ms + word_ms * k as u64 + 200, Input::Words(words));
        }
        let facts: Vec<Fact> = (0..said.uses.len()).map(|k| said.fact(k, State::Held, 0, votes(&said, k, 0), said.uses[k].1, &said.uses)).collect();
        self.ids.lines.insert(said.id.clone(), (side, start_ms));
        for fact in &facts {
            self.ids.facts.insert(fact.id.clone(), (said.id.clone(), fact.kind.clone(), fact.in_heard.expect("a place")));
        }
        // Every way this line can be written, for the one who translates.
        for ways in 0..1usize << said.uses.len() {
            let uses: Uses = said.uses.iter().enumerate().map(|(k, (piece, _))| (*piece, ways >> k & 1)).collect();
            self.translations.insert(write(sentence, &uses, &lang), write(sentence, &uses, &to));
        }
        let words = heard_words(&text, (start_ms, end_ms), &facts, &[]);
        let end = End {
            side,
            ear_line: ear_line(&said.id),
            start_ms,
            end_ms,
            text,
            words,
            conf: Some(0.9),
            lang: Some(lang),
            dialect: None,
            speaker: None,
            echo: false,
            cut: false,
            sound: None,
            translation: None,
            ear1: None,
        };
        self.put(end_ms + 400, Input::End(end));
        said
    }

    /// Ear 2 answers `after` ms after the end of the line.
    pub fn settle(&mut self, said: &Said, after: u64, ear2: &[Ear2Says]) {
        let facts: Vec<Fact> = (0..said.uses.len())
            .map(|k| {
                let word = PIECES[said.uses[k].0].kind == "word";
                let (state, votes) = match ear2[k] {
                    Ear2Says::Same => (State::Clear, votes(said, k, 2)),
                    Ear2Says::Quiet => (State::Held, votes(said, k, 2)),
                    // An ordinary word is checked quietly.
                    Ear2Says::Other if word => (State::Held, [1, 1]),
                    Ear2Says::Other => (State::Checking, [1, 1]),
                };
                let tries = u32::from(state == State::Checking);
                said.fact(k, state, tries, votes, best(said, k), &said.uses)
            })
            .collect();
        let agrees = !ear2.contains(&Ear2Says::Other);
        let shown = Shown { text: said.text.clone(), from: Ear::Ear1, names: false, corrected: false, stable: None };
        let ear2 = Some(Ear2 { ms: after, agrees, text: None });
        let input = Settled { line_id: said.id.clone(), made_from: said.text.clone(), shown, ears: 2, ear2, facts };
        self.put(said.end_ms + after, Input::Settled(input));
    }

    /// Listening again to fact `k` from `at` on, and how it ends 600 ms later. The other facts stand as ear 1 wrote them.
    pub fn listen(&mut self, said: &Said, k: usize, at: u64, tries: u32, ends: Ends) {
        let news = |fact: Fact, words: Option<String>, by: By| {
            Input::Fact(FactNews { line_id: said.id.clone(), made_from: said.text.clone(), fact, words, round: 1, by, vote: false })
        };
        let word = PIECES[said.uses[k].0].kind == "word";
        if !word {
            for t in 2..=tries {
                self.put(at + 80 * u64::from(t), news(said.fact(k, State::Checking, t, [1, 1], best(said, k), &said.uses), None, By::Ears));
            }
        }
        let tries = if word { 0 } else { tries };
        let end = at + 600;
        match ends {
            Ends::With(way) => {
                let mut votes = [1, 1];
                votes[way] = 2;
                let words = (way != said.uses[k].1).then(|| PIECES[said.uses[k].0].ways[way].words[index(&said.lang)].to_string());
                self.put(end, news(said.fact(k, State::Clear, tries, votes, way, &said.uses), words, By::ListenAgain));
            }
            Ends::Open => {
                let state = if word { State::Unsure } else { State::Ask };
                self.put(end, news(said.fact(k, state, tries, [2, 2], best(said, k), &said.uses), None, By::ListenAgain));
            }
            Ends::Never => {}
        }
    }

    /// A card about fact `k` of a line whose words are still those of ear 1, with a sentence and an offer in the deal.
    pub fn help(&mut self, said: &Said, k: usize, at: u64, id: u64, check: u8) {
        let quote = json!({"kind": "this_call", "line_id": said.id, "start_ms": said.start_ms, "end_ms": said.end_ms, "said_by": said.side,
            "quote": said.text, "quote_lang": said.lang});
        let why = json!({"line_id": said.id, "fact_id": format!("{}/f{}", said.id, k + 1)});
        let fact = said.fact(k, State::Clear, 0, [2, 2], said.uses[k].1, &said.uses);
        let mut now = json!({"kind": fact.kind, "value": fact.value});
        if let Some(unit) = &fact.unit {
            now["unit"] = unit.as_str().into();
        }
        let level = if check == 9 { "green" } else { "amber" };
        let mut card = json!({"id": format!("card-{id}"), "check": check, "level": level, "title_key": "check.changed_in_call", "file_id": "p_1",
            "vars": {"before": now, "now": now}, "proof": [quote], "why": why});
        if check == 4 {
            (card["title_key"], card["vars"], card["proof"]) = ("check.day_off".into(), a_week(), json!([a_calendar()]));
        }
        let from = || vec![MadeFrom { line_id: said.id.clone(), text: said.text.clone() }];
        let card: Card = serde_json::from_value(card).expect("a card");
        self.put(at, Input::Card(FromChecks { made_from: from(), item: card }));
        let say = json!({"id": format!("say-{id}"), "purpose": "reply", "lang": self.them, "text": "Let us keep what we said.", "file_id": "p_1",
            "card_id": format!("card-{id}"), "why": why});
        let say: Say = serde_json::from_value(say).expect("a sentence");
        self.put(at + 700, Input::Say(FromChecks { made_from: from(), item: say }));
        let names = json!({"en": "First point", "ar": "النقطة الأولى", "ur": "پہلا نکتہ"});
        let deal = json!({"state": "draft", "file_id": "p_1", "items": [{"id": "ag-1", "version": 0, "topic": {"id": "t-1", "names": names},
            "offer": {"value": now, "by": said.side, "state": "proposed", "proof": [quote]}}]});
        let deal: Agreed = serde_json::from_value(deal).expect("a deal");
        self.put(at + 60, Input::Agreed(FromDeal { made_from: from(), item: deal, keeps: Vec::new() }));
    }

    pub fn card_gone(&mut self, at: u64, id: u64, reason: Reason) {
        self.put(at, Input::CardGone(Away { id: format!("card-{id}"), reason }));
        self.put(at + 5, Input::SayGone(Away { id: format!("say-{id}"), reason }));
    }

    /// The recording ends, and `after` ms later the call.
    pub fn end(&mut self, at: u64, after: u64) {
        self.put(at, Input::Call(fields(json!({"state": "after", "captions": "off", "wall": wall(at)}))));
        self.put(at + after, Input::Call(fields(json!({"state": "ended", "wall": wall(at + after)}))));
    }

    pub fn script(mut self, name: &str) -> Script {
        self.moves.sort_by_key(|one| one.at);
        let begin = Begin { call: "c_made_up".into(), state: a_state(&self.me, &self.them), hear_all_of_me: false, doubts_models: false };
        Script { name: name.into(), begin, moves: self.moves, ids: self.ids }
    }
}

/// What a card about a day off says: the second Friday of 2027, in the week of London and Riyadh.
pub fn a_week() -> Value {
    let days: Vec<Value> = (11..18).map(|day| json!({"date": format!("2027-01-{day}"), "off": day >= 15})).collect();
    json!({"date": "2027-01-15", "country": "SA", "reason": "holiday", "holiday": {"en": "Eid", "ar": "العيد", "ur": "عید"}, "expected": true,
        "better": "2027-01-14", "days": days})
}

pub fn a_calendar() -> Value {
    json!({"kind": "calendar", "country": "SA", "date": "2027-01-15", "source": "https://example.org"})
}

pub fn fields(value: Value) -> Map<String, Value> {
    value.as_object().expect("an object").clone()
}

/// The time of day of the made-up calls: they begin at 11:00.
pub fn wall(at: u64) -> String {
    let s = at / 1000;
    format!("2026-12-22T{:02}:{:02}:{:02}+03:00", 11 + s / 3600, s / 60 % 60, s % 60)
}

/// The votes after `ears` ears heard what ear 1 wrote (0: only ear 1).
fn votes(said: &Said, k: usize, ears: u32) -> [u32; 2] {
    let mut votes = [0, 0];
    votes[said.uses[k].1] = ears.max(1);
    votes
}

/// The best reading so far is the one of ear 1; but a "not" that one ear heard counts until it is known.
fn best(said: &Said, k: usize) -> usize {
    let (piece, first) = said.uses[k];
    if PIECES[piece].ways[first].value == "null" { 1 - first } else { first }
}

/// Nobody can hear this line again, or this fact of it.
pub fn not_again(line_id: &str, fact: Option<(&str, u32)>, why: WhyNot) -> Input {
    let (fact_id, round) = (fact.map(|fact| fact.0.to_string()), fact.map(|fact| fact.1));
    Input::NotHeardAgain(NotHeardAgain { line_id: line_id.to_string(), fact_id, round, why })
}

/// The other side of a made-up call in a storm: it translates what it is asked for, listens again when our user wants it,
/// and taps on what is on the screen.
pub struct Others {
    pub ids: Ids,
    pub translations: BTreeMap<String, String>,
    random: Random,
    /// The die of the model that translates every line: its jobs change nothing else in a call of the same seed.
    every_line: Random,
    call: String,
}

impl Others {
    pub fn new(ids: Ids, translations: BTreeMap<String, String>, seed: u64, call: &str) -> Self {
        Others { ids, translations, random: Random::new(seed ^ 0xa5a5), every_line: Random::new(seed ^ 0x5a5a), call: call.into() }
    }
}

impl Others {
    /// One model, or two that were asked at the same moment. Whoever answers first says that the other one may still come. Now and then
    /// one of them says nothing, says something else, or fails, and of a failure the app hears only when nothing more comes.
    fn every_line(&mut self, job: &madad_record::output::Translate) -> Vec<(u64, Input)> {
        let random = &mut self.every_line;
        let mut ends = Vec::new();
        for stands_in in [false, true].into_iter().take(1 + usize::from(random.chance(60))) {
            let text = match random.from(0, 19) {
                0 => None,
                2 => Some(None),
                1 => Some(Some(random.one_of(&self.translations.values().collect::<Vec<_>>()).to_string())),
                _ => Some(Some(self.translations.get(&job.text).cloned().unwrap_or_else(|| job.text.clone()))),
            };
            let slowest = if random.chance(80) { 1_200 } else { 7_000 };
            ends.push((random.from(150, slowest), stands_in, text));
        }
        ends.sort_by_key(|(after, ..)| *after);
        let last = ends.len() - 1;
        let (line_id, made_from) = (&job.line_id, &job.text);
        let answer = |(k, (after, stands_in, text)): (usize, (u64, bool, Option<Option<String>>))| {
            let more = k < last;
            let input = match text? {
                Some(text) => Input::Translation(madad_record::input::Translated {
                    line_id: line_id.clone(),
                    made_from: made_from.clone(),
                    text,
                    again: Some(false),
                    by: Some(if stands_in { "two" } else { "one" }.to_string()),
                    every_line: true,
                    stands_in,
                    more,
                }),
                None if more => return None,
                None => Input::NotTranslated(NotTranslated { line_id: line_id.clone(), every_line: true, made_from: Some(made_from.clone()) }),
            };
            Some((after, input))
        };
        ends.into_iter().enumerate().filter_map(answer).collect()
    }
}

impl Relay for Others {
    fn see(&mut self, message: &Envelope) {
        self.ids.see(message);
    }

    fn fit(&mut self, input: Input, seen: &Reader) -> Input {
        self.ids.fit(input, seen)
    }

    fn answer(&mut self, job: &Job, seen: &Reader) -> Vec<(u64, Input)> {
        self.ids.answer(job, seen);
        let random = &mut self.random;
        match job {
            // No engine for its language, or its sound is gone. What ear 2 says to it may still come.
            Job::SecondEar(job) if random.chance(5) => vec![(random.from(20, 7_000), not_again(&job.line_id, None, WhyNot::NoEar))],
            Job::Translate(job) if job.every_line => self.every_line(job),
            Job::Translate(job) => {
                // Now and then nobody answers or nobody can do it, or the translation says something else.
                let text = match random.from(0, 19) {
                    0 => return Vec::new(),
                    2 => return vec![(random.from(20, 1_200), Input::NotTranslated(NotTranslated { line_id: job.line_id.clone(), every_line: false, made_from: None }))],
                    1 => random.one_of(&self.translations.values().collect::<Vec<_>>()).to_string(),
                    _ => self.translations.get(&job.text).cloned().unwrap_or_else(|| job.text.clone()),
                };
                let slowest = if random.chance(80) { 1_200 } else { 4_000 };
                let after = random.from(150, slowest);
                let input = madad_record::input::Translated { line_id: job.line_id.clone(), made_from: job.text.clone(), text, again: Some(job.again), by: None, every_line: false, stands_in: false, more: false };
                vec![(after, Input::Translation(input))]
            }
            Job::ListenAgain(job) if !job.fact.readings.is_empty() && random.chance(80) => {
                let which = random.from(0, job.fact.readings.len() as u64 - 1) as usize;
                let mut fact = Fact { in_translation: None, question: None, tries: Some(2), ..job.fact.clone() };
                // One more engine has heard it. It hears it once, how often it is asked.
                let ears = seen.lines.get(&job.line_id).map_or(1, |line| line.ears) + 1;
                fact.readings[which].ears = (fact.readings[which].ears + 1).min(ears);
                fact.value = fact.readings[which].value.clone();
                fact.unit = fact.readings[which].unit.clone();
                fact.ears = Some(fact.readings[which].ears);
                let open = fact.readings.len() > 1 && random.chance(30);
                fact.state = match (open, fact.kind == "word") {
                    (false, _) => State::Clear,
                    (true, false) => State::Ask,
                    (true, true) => State::Unsure,
                };
                let words = (!open).then(|| fact.readings[which].text.clone());
                let news =
                    FactNews { line_id: job.line_id.clone(), made_from: job.shown.clone(), fact, words, round: job.round, by: By::ListenAgain, vote: false };
                vec![(random.from(400, 3_000), Input::Fact(news))]
            }
            Job::ListenAgain(job) if random.chance(60) => {
                let why = *random.one_of(&[WhyNot::TooOld, WhyNot::Gap, WhyNot::Busy, WhyNot::NotHere, WhyNot::Other]);
                vec![(random.from(20, 3_000), not_again(&job.line_id, Some((&job.fact_id, job.round)), why))]
            }
            Job::Command(command) => self.obey(command, seen),
            _ => Vec::new(),
        }
    }

    fn tap(&mut self, which: u64, seen: &Reader) -> Option<Input> {
        // The last two bits do not count: another number of the same four is a second command that wants the same.
        let mut random = Random::new(which >> 2);
        let facts: Vec<(&Line, &Fact)> = seen.lines.values().flat_map(|line| line.facts.iter().map(move |fact| (line, fact))).collect();
        let asked: Vec<&(&Line, &Fact)> = facts.iter().filter(|(_, fact)| fact.state == State::Ask).collect();
        let (command, data) = match random.from(0, 13) {
            0..=3 if !facts.is_empty() => {
                let (line, fact) = if asked.is_empty() { random.one_of(&facts) } else { *random.one_of(&asked) };
                let reading = random.from(0, fact.readings.len() as u64);
                ("fact.pick", json!({"line_id": line.id, "fact_id": fact.id, "reading": reading}))
            }
            4..=5 if !facts.is_empty() => {
                let (line, fact) = random.one_of(&facts);
                let at = random.chance(70).then_some(fact.in_shown);
                ("line.listen_again", if let Some(at) = at { json!({"line_id": line.id, "at": at}) } else { json!({"line_id": line.id}) })
            }
            6 => {
                let card = seen.card.as_ref().map_or("card-0", |card| &card.id);
                (*random.one_of(&["card.close", "card.not_important", "card.wrong"]), json!({"card_id": card}))
            }
            7 => (*random.one_of(&["say.close", "say.another"]), json!({"id": seen.say.as_ref().map_or("say-0", |say| &say.id)})),
            9 => {
                let days = seen.card.as_ref().and_then(|card| card.vars.as_ref()?.get("days")?.as_array()).cloned().unwrap_or_default();
                let date = if days.is_empty() || random.chance(10) { "2027-02-30".into() } else { random.one_of(&days)["date"].clone() };
                let card = seen.card.as_ref().filter(|_| !random.chance(10)).map_or("card-0", |card| &card.id);
                ("card.day", json!({"card_id": card, "date": date}))
            }
            10..=11 => (*random.one_of(&["agreed.they_said_yes", "agreed.stop"]), json!({})),
            12 => ("say.missed", json!({})),
            // Without words our user wants any good answer to what the other side said last.
            8 => (
                *random.one_of(&["agreed.read_back", "agreed.i_said_it", "agreed.send_card", "say.ask", "no.such_command"]),
                json!({"text": if which.is_multiple_of(2) { "x" } else { "" }}),
            ),
            _ => ("level.set", json!({"level": random.one_of(&["captions", "needed", "every_line"])})),
        };
        // The same number is the same tap: it counts once.
        let call = if random.chance(95) { &self.call } else { "c_another" };
        Some(Input::Command(Command { command: command.into(), command_id: format!("k-{which}"), call: call.into(), data: fields(data) }))
    }
}

impl Others {
    /// The relay does what our user wants from it. It answers late, and now and then wrongly.
    fn obey(&mut self, command: &Command, seen: &Reader) -> Vec<(u64, Input)> {
        let random = &mut self.random;
        let after = random.from(50, 3_000);
        let file_id = seen.state.as_ref().and_then(|state| state.file_id.clone());
        let words = |line: &Line| MadeFrom { line_id: line.id.clone(), text: line.shown.text.clone() };
        let deal = |item: Agreed| Input::Agreed(FromDeal { made_from: Vec::new(), item: Agreed { file_id: file_id.clone(), ..item }, keeps: Vec::new() });
        match command.command.as_str() {
            _ if random.chance(10) => Vec::new(),
            "card.day" => {
                let (Some(card), Some(date)) = (&seen.card, command.data.get("date")) else { return Vec::new() };
                let mut card = Card { since_ms: None, ..card.clone() };
                if let Some(vars) = &mut card.vars {
                    vars.insert("better".into(), date.clone());
                }
                let Some(why) = card.why.clone() else { return Vec::new() };
                let made_from: Vec<MadeFrom> = seen.lines.get(&why.line_id).map(words).into_iter().collect();
                let day = date.as_str().unwrap_or_default();
                let say = json!({"id": format!("day-{day}-{}", seen.last), "purpose": "reply", "lang": "en", "text": format!("Does {day} suit you?"),
                    "file_id": file_id, "card_id": card.id, "why": why});
                let say = FromChecks { made_from: made_from.clone(), item: serde_json::from_value(say).expect("a sentence") };
                vec![(after, Input::Card(FromChecks { made_from, item: card })), (after + 10, Input::Say(say))]
            }
            "say.missed" => {
                // Whoever makes the points sends the newest lines, and now and then too many, one that is gone or an old one.
                let settled = |line: &&&Line| line.translation.as_ref().is_none_or(|one| one.state != TranslationState::Moving) || random.chance(30);
                let newest = seen.newest_first();
                let newest: Vec<&Line> = newest.iter().filter(settled).copied().collect();
                let many = if random.chance(70) { random.from(1, 3) } else { 9 };
                let skip = if random.chance(85) { 0 } else { random.from(0, newest.len() as u64) as usize };
                let told: Vec<&Line> = newest.into_iter().skip(skip).take(many as usize).collect();
                let mut points: Vec<Value> = told.iter().map(|line| json!({"line_id": line.id, "text": "They told us what suits them."})).collect();
                if random.chance(10) {
                    points.push(json!({"line_id": "them-99", "text": "Nobody said this."}));
                }
                let mut say = json!({"id": format!("missed-{}", seen.last), "purpose": "missed", "lang": "en", "points": points, "file_id": file_id,
                    "why": {"line_id": told.first().map_or("them-1", |line| &line.id)}});
                match random.from(0, 19) {
                    0 => say["text"] = "They told us what suits them.".into(),
                    1 => say["note"] = json!({"lang": "en", "text": "You can go on."}),
                    2 if !told.is_empty() => say["points"][0]["text"] = " ".into(),
                    3 => say["sources"] = json!([a_calendar()]),
                    _ => {}
                }
                let made_from = if random.chance(50) { told.into_iter().map(words).collect() } else { Vec::new() };
                let Ok(item) = serde_json::from_value(say) else { return Vec::new() };
                vec![(after, Input::Say(FromChecks { made_from, item }))]
            }
            "say.ask" => {
                // The answer stands on what was said in this call: on another line than the one it is about, mostly.
                let settled: Vec<&Line> = seen.lines.values().filter(|line| line.end_ms.is_some() && line.side != Side::Both).collect();
                if settled.is_empty() {
                    return Vec::new();
                }
                let sure: Vec<&Line> = settled.iter().filter(|line| line.facts.iter().any(|fact| fact.state == State::Clear)).copied().collect();
                let (about, quoted) = (*random.one_of(&settled), *random.one_of(if sure.is_empty() { &settled } else { &sure }));
                let quote = json!({"kind": "this_call", "line_id": quoted.id, "start_ms": quoted.start_ms, "end_ms": quoted.end_ms, "said_by": quoted.side,
                    "quote": quoted.shown.text, "quote_lang": quoted.lang});
                let say = json!({"id": format!("answer-{}", seen.last), "purpose": "answer", "lang": "en", "text": "This is what they said.",
                    "file_id": file_id, "why": {"line_id": about.id}, "sources": [quote]});
                let Ok(item) = serde_json::from_value(say) else { return Vec::new() };
                let mut answers = vec![(after, Input::Say(FromChecks { made_from: vec![words(about), words(quoted)], item }))];
                // Our user reads the answer, and wants a price in what it quotes heard again.
                if let Some(fact) = quoted.facts.iter().find(|fact| fact.state == State::Clear).filter(|_| random.chance(60)) {
                    let again = Command {
                        command: "line.listen_again".into(),
                        command_id: format!("again-{}", seen.last),
                        call: self.call.clone(),
                        data: fields(json!({"line_id": quoted.id, "at": fact.in_shown})),
                    };
                    answers.push((after + random.from(100, 3_000), Input::Command(again)));
                    // By then he may have closed it, and only the side panel still shows it.
                    if random.chance(50) {
                        let close = Command {
                            command: "say.close".into(),
                            command_id: format!("close-{}", seen.last),
                            call: self.call.clone(),
                            data: fields(json!({"id": format!("answer-{}", seen.last)})),
                        };
                        answers.push((after + 50, Input::Command(close)));
                    }
                }
                answers
            }
            "agreed.read_back" if !seen.agreed.items.is_empty() => {
                let mut item = Agreed { state: AgreedState::ReadingBack, agreed_at: None, ..seen.agreed.clone() };
                item.items.iter_mut().filter_map(|item| item.offer.as_mut()).for_each(|offer| offer.state = OfferState::ReadBack);
                vec![(after, deal(item))]
            }
            "agreed.i_said_it" if seen.agreed.state == AgreedState::ReadingBack => {
                let mut item = Agreed { state: AgreedState::WaitingThem, ..seen.agreed.clone() };
                item.items.iter_mut().filter_map(|item| item.offer.as_mut()).for_each(|offer| offer.state = OfferState::YesMe);
                let mut answers = vec![(after, deal(item.clone()))];
                // Two ears hear their yes.
                if random.chance(40) {
                    for item in &mut item.items {
                        if let Some(offer) = item.offer.take() {
                            (item.deal, item.version) = (Some(Deal { value: offer.value, proof: offer.proof }), item.version + 1);
                        }
                    }
                    (item.state, item.agreed_at) = (AgreedState::Agreed, seen.state.as_ref().map(|state| state.wall.clone()));
                    answers.push((after + random.from(500, 6_000), deal(item)));
                }
                answers
            }
            _ => Vec::new(),
        }
    }
}

/// A small call from a seed, with its translations.
pub fn any(seed: u64) -> (Script, BTreeMap<String, String>) {
    let mut random = Random::new(seed);
    let (me, them) = (*random.one_of(&LANGS), *random.one_of(&LANGS));
    let mut talk = Talk::new(me, them);
    let one_microphone = random.chance(8);
    let lines = random.from(3, 9);
    let mut free = [1_000u64, 1_000];
    let mut last = 0;
    for k in 0..lines {
        let mine = random.chance(40);
        let side = if one_microphone {
            Side::Both
        } else if mine {
            Side::Me
        } else {
            Side::Them
        };
        let own = usize::from(mine && !one_microphone);
        // The two sides may speak at the same time, one side never twice.
        let quiet = if random.chance(25) { 0 } else { last };
        let start = free[own].max(quiet) + random.from(100, 1_500);
        let sentence = random.from(0, sentences() as u64 - 1) as usize;
        let uses: Uses = (0..holes(sentence)).map(|_| (random.from(0, kinds() as u64 - 1) as usize, random.from(0, 1) as usize)).collect();
        let facts = uses.len();
        let said = talk.say(side, start, sentence, uses, random.from(180, 420), random.chance(60));
        free[own] = said.end_ms + 450;
        last = last.max(said.end_ms);
        if side == Side::Both && random.chance(50) {
            continue;
        }
        let ear2: Vec<Ear2Says> =
            (0..facts).map(|_| *random.one_of(&[Ear2Says::Same, Ear2Says::Same, Ear2Says::Quiet, Ear2Says::Other, Ear2Says::Other])).collect();
        let after = random.from(600, 1_300);
        talk.settle(&said, after, &ear2);
        for (i, says) in ear2.iter().enumerate() {
            let at = said.end_ms + after + random.from(100, 1_500);
            match says {
                Ear2Says::Same => {
                    if random.chance(35) {
                        let check = *random.one_of(&[1, 2, 3, 4, 5]);
                        talk.help(&said, i, at, k * 10 + i as u64, check);
                        if random.chance(60) {
                            let reason = *random.one_of(&[Reason::Answered, Reason::Expired]);
                            talk.card_gone(at + random.from(800, 9_000), k * 10 + i as u64, reason);
                        }
                    }
                }
                Ear2Says::Quiet => talk.listen(&said, i, at, 0, *random.one_of(&[Ends::With(said.uses[i].1), Ends::Never])),
                Ear2Says::Other => {
                    let ends = *random.one_of(&[Ends::With(0), Ends::With(1), Ends::Open, Ends::Open, Ends::Never]);
                    talk.listen(&said, i, at, random.from(1, 3) as u32, ends);
                }
            }
        }
    }
    let at = last + random.from(200, 9_000);
    talk.end(at, random.from(300, 8_000));
    let translations = std::mem::take(&mut talk.translations);
    (talk.script(&format!("made-up {seed}")), translations)
}

/// Whether the call is over for a reader.
pub fn is_over(reader: &Reader) -> bool {
    reader.state.as_ref().is_some_and(|state| state.state == Moment::Ended)
}
