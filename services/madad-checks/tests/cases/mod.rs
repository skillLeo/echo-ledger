//! The rows of `data/cases.json` as calls: a file, the lines, what the first look answers, and what comes out.
#![allow(dead_code)]

use madad_checks::{Checks, Look, LookId, Step, Tap};
use madad_record::record::{Agreed, Line, State};
use serde_json::{Map, Value, json};

use super::talk::{call, give_pack, json as json_of, later, line, state};

const TABLE: &str = include_str!("../../data/cases.json");

pub struct Rows {
    files: Value,
    topics: Value,
    pub rows: Vec<Value>,
    /// The deals of the files stand in the word that was said ("5000 riyal"), as in docs/MADAD_PACK.md, and not in the code.
    pub in_words: bool,
}

pub fn text<'a>(row: &'a Value, field: &str) -> &'a str {
    row[field].as_str().unwrap_or_default()
}

/// "5000 SAR", "500 SAR/month", "50%", "2 month", "15-1", "15-1-2027", "month 2", "10", or words.
pub fn worth(short: &str) -> Value {
    let number = |text: &str| text.parse::<f64>().ok().map(|number| if number.fract() == 0.0 { json!(number as i64) } else { json!(number) });
    let parts: Vec<i64> = short.split('-').filter_map(|part| part.parse().ok()).collect();
    if let Some(percent) = short.strip_suffix('%').and_then(number) {
        return json!({"kind": "percent", "value": percent});
    }
    if let Some(month) = short.strip_prefix("month ").and_then(number) {
        return json!({"kind": "month", "value": month});
    }
    match (parts.as_slice(), short.split_once(' ')) {
        ([day, month], None) => return json!({"kind": "date", "value": {"day": day, "month": month}}),
        ([day, month, year], None) => return json!({"kind": "date", "value": {"day": day, "month": month, "year": year}}),
        (_, Some((value, unit))) if number(value).is_some() => {
            let kind = if ["day", "week", "month", "year"].contains(&unit) { "duration" } else { "amount" };
            let (unit, per) = unit.split_once('/').map_or((unit, None), |(unit, per)| (unit, Some(per)));
            let mut worth = json!({"kind": kind, "value": number(value), "unit": unit});
            if let Some(per) = per {
                worth["per"] = json!(per);
            }
            return worth;
        }
        _ => {}
    }
    match number(short) {
        None if short == "Included" => json!({"kind": "text", "names": {"en": "Included", "ar": "ضمن السعر", "ur": "قیمت میں شامل"}}),
        Some(number) => json!({"kind": "number", "value": number}),
        None => json!({"kind": "text", "names": {"en": short, "ar": short, "ur": short}}),
    }
}

/// The same the other way round.
pub fn short(worth: &Value) -> String {
    let value = &worth["value"];
    let per = worth["per"].as_str().map(|per| format!("/{per}")).unwrap_or_default();
    match text(worth, "kind") {
        "percent" => format!("{value}%"),
        "month" => format!("month {value}"),
        "date" => ["day", "month", "year"].iter().filter_map(|part| value.get(part)).map(ToString::to_string).collect::<Vec<_>>().join("-"),
        "text" => text(&worth["names"], "en").into(),
        "number" => format!("{value}{per}"),
        _ => format!("{value} {}{per}", text(worth, "unit")),
    }
}

impl Rows {
    pub fn read() -> Self {
        Self::of(TABLE)
    }

    /// Another table of the same form.
    pub fn of(table: &str) -> Self {
        let mut table: Value = serde_json::from_str(table).expect("a table is valid JSON");
        let rows = table["rows"].as_array_mut().map(std::mem::take).expect("rows");
        Rows { files: table["files"].take(), topics: table["topics"].take(), rows, in_words: false }
    }

    /// The pack of this file. Every deal and everything that is apart gets a proof that opens.
    pub fn pack(&self, name: &str) -> Value {
        let mut file = self.files[name].clone();
        assert!(file.is_object(), "no file {name}");
        let topics = file["topics"].as_array().expect("topics").iter().map(|topic| {
            let (id, change) = match topic {
                Value::String(id) => (id.as_str(), Map::new()),
                _ => (text(topic, "id"), topic.as_object().expect("a topic").clone()),
            };
            let mut topic = self.topics[id].clone();
            assert!(topic.is_object(), "no topic {id}");
            topic.as_object_mut().expect("a topic").extend(change);
            topic["id"] = json!(id);
            if let Some(mut deal) = topic["deal"].as_str().map(worth) {
                let word = file["money"].as_object().into_iter().flatten().find(|(word, code)| *word != "bare" && **code == deal["unit"]);
                if let Some((word, _)) = word.filter(|_| self.in_words) {
                    deal["unit"] = json!(word);
                }
                topic["deal"] = json!({"value": deal, "proof": [{"kind": "call", "recording_id": "r_old", "start_ms": 1_000, "end_ms": 2_000, "said_by": "them",
                                       "quote": format!("the deal about {id}"), "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]});
            }
            if let Some(how) = topic["apart"].as_str() {
                topic["apart"] = json!({"how": how, "proof": [{"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2, "quote": format!("{id}: apart"), "quote_lang": "en"}]});
            }
            topic
        });
        file["topics"] = topics.collect();
        (file["pack"], file["version"], file["file_id"]) = (json!("1.1"), json!(1), json!("p_test"));
        file
    }

    pub fn open(&self, row: &Value) -> Checks {
        self.open_with(Checks::new().with_extra_work(), row)
    }

    fn open_with(&self, mut checks: Checks, row: &Value) -> Checks {
        let has_file = !row["file"].is_null();
        state(&mut checks, &call(has_file.then_some("p_test")), 0);
        if has_file {
            give_pack(&mut checks, &self.pack(text(row, "file")));
        }
        checks
    }

    /// Everything the row gives out, each with the number of its line, and the call as it stands then.
    pub fn play(&self, row: &Value) -> Result<(Vec<String>, Checks), String> {
        self.play_with(Checks::new().with_extra_work(), row)
    }

    /// The same with checks that show less or more.
    pub fn play_with(&self, checks: Checks, row: &Value) -> Result<(Vec<String>, Checks), String> {
        let mut talk = Talk { checks: self.open_with(checks, row), lines: Vec::new(), cards: Vec::new(), proofs: Vec::new(), out: Vec::new(), is_seen: row["unseen"] != true };
        for said in row["lines"].as_array().expect("lines") {
            talk.hear(said).map_err(|error| format!("{}: {error}", text(row, "id")))?;
        }
        Ok((talk.out, talk.checks))
    }
}

/// A call after a pack as the server made it, with the file `p_test` open: what comes out, and the proofs of each card of checks 1 to 3.
pub fn play_pack(pack: &Value, lines: &[Value]) -> Result<(Vec<String>, Vec<Value>), String> {
    let mut checks = Checks::new().with_extra_work();
    state(&mut checks, &call(Some("p_test")), 0);
    give_pack(&mut checks, pack);
    let mut talk = Talk { checks, lines: Vec::new(), cards: Vec::new(), proofs: Vec::new(), out: Vec::new(), is_seen: true };
    lines.iter().try_for_each(|said| talk.hear(said))?;
    Ok((talk.out, talk.proofs))
}

struct Talk {
    checks: Checks,
    lines: Vec<Line>,
    /// The ids of its cards, the newest last.
    cards: Vec<String>,
    /// What each of its cards opens.
    proofs: Vec<Value>,
    out: Vec<String>,
    /// Our user looks at every card.
    is_seen: bool,
}

impl Talk {
    /// `[side, text, look]`, or something that happens: `["tap", "wrong"]`, `["agreed", "website", "4500 SAR"]`, `["doubt", 1]` or
    /// only its second fact `["doubt", 1, 2]`, `["clear", 1]`, `["gone", 1]`, `["heard", 1, text, look]`.
    fn hear(&mut self, said: &Value) -> Result<(), String> {
        let word = |at: usize| said[at].as_str().unwrap_or_default();
        let at = said[1].as_u64().map(|n| n as usize - 1);
        match word(0) {
            "tap" => {
                let tap = match word(1) {
                    "wrong" => Tap::Wrong,
                    "not_important" => Tap::NotImportant,
                    _ => Tap::Close,
                };
                let card = self.cards.last().ok_or("no card to tap")?.clone();
                let out = self.checks.tap(&card, tap);
                self.write(out);
            }
            "agreed" => {
                let names = json!({"en": word(1), "ar": word(1), "ur": word(1)});
                let proof = json!([{"kind": "user", "text": "Yes", "at": "2026-12-22T11:03:00+03:00"}]);
                let agreed = json!({"state": "agreed", "file_id": "p_test", "items": [{"id": "ag-1", "version": 2, "topic": {"id": word(1), "names": names}, "deal": {"value": worth(word(2)), "proof": proof}}]});
                let out = self.checks.deal(&serde_json::from_value::<Agreed>(agreed).map_err(|error| error.to_string())?);
                self.write(out);
            }
            "gone" => {
                let id = self.lines[at.ok_or("which line")?].id.clone();
                let out = self.checks.line_gone(&id);
                self.write(out);
            }
            "doubt" | "clear" => {
                let line = &mut self.lines[at.ok_or("which line")?];
                let state = if word(0) == "doubt" { State::Checking } else { State::Clear };
                *line = match said[2].as_u64() {
                    // Only one of its facts.
                    Some(n) => {
                        let mut line = Line { rev: line.rev + 1, state, ..line.clone() };
                        line.facts[n as usize - 1].state = state;
                        line
                    }
                    None => later(line, line.rev + 1, state),
                };
                let line = line.clone();
                let (_, out) = self.checks.line(&line);
                self.write(out);
            }
            "heard" => {
                let old = &self.lines[at.ok_or("which line")?];
                let new = Line { rev: old.rev + 1, ..line(&old.id, old.start_ms, word(2)) };
                self.lines[at.ok_or("which line")?] = new.clone();
                self.say(new, said.get(3))?;
            }
            who => {
                // "them/B" is another person on their side.
                let (side, speaker) = who.split_once('/').map_or((who, None), |(side, speaker)| (side, Some(speaker.to_string())));
                let n = self.lines.len();
                let new = Line { speaker, ..line(&format!("{side}-{}", n + 1), 4_000 * (n as u64 + 1), word(1)) };
                self.lines.push(new.clone());
                self.say(new, said.get(2))?;
            }
        }
        Ok(())
    }

    fn say(&mut self, line: Line, look: Option<&Value>) -> Result<(), String> {
        let (step, out) = self.checks.line(&line);
        self.write(out);
        let text = &line.shown.text;
        let out = match (step, look) {
            (Step::Quiet, None) => return Ok(()),
            (Step::Quiet, Some(_)) => return Err(format!("nobody asks about {text:?}")),
            (Step::Look(_), None) => return Err(format!("{text:?} is asked about")),
            (Step::Look(id), Some(look)) if look == "late" => self.checks.no_look(&id),
            (Step::Look(id), Some(look)) => self.answer(&id, &line, look)?,
        };
        self.write(out);
        Ok(())
    }

    fn answer(&mut self, id: &LookId, line: &Line, look: &Value) -> Result<Vec<madad_checks::Out>, String> {
        let lies = self.checks.counts().lies;
        let out = self.checks.look(id, Look::new(answer(line, look)));
        if self.checks.counts().lies > lies { Err(format!("the answer does not fit {:?}", line.shown.text)) } else { Ok(out) }
    }

    /// The cards of checks 1 to 3. The other checks have tables of their own, and a line may well be something for two of them.
    fn write(&mut self, out: Vec<madad_checks::Out>) {
        let n = self.lines.len();
        for out in json_of(out) {
            if let Some(gone) = out.get("gone").filter(|gone| self.cards.iter().any(|id| *id == gone["id"])) {
                self.out.push(format!("{n}: {}", text(gone, "reason")));
            }
            let Some(card) = out.get("card").map(|card| &card["item"]).filter(|card| is_of_a_deal(card)) else { continue };
            let id = text(card, "id").to_string();
            let again = if self.cards.contains(&id) { "same " } else { "" };
            self.out.push(format!("{n}: {again}{}", describe(card)));
            if self.is_seen {
                self.checks.shown(&id);
            }
            self.cards.push(id);
            self.proofs.push(card["proof"].clone());
        }
    }
}

/// A card of checks 1 to 3.
pub fn is_of_a_deal(card: &Value) -> bool {
    card["check"].as_u64().is_some_and(|check| check <= 3)
}

/// `1 website: 5000 SAR > 4000 SAR for website + app`
pub fn describe(card: &Value) -> String {
    let vars = &card["vars"];
    let ids = |topics: &Value| topics.as_array().into_iter().flatten().map(|topic| text(topic, "id")).collect::<Vec<_>>().join(" + ");
    let topic = text(&card["topic"], "id");
    match card["check"].as_u64() {
        Some(1) => {
            let whole = if vars["now_for"].is_null() { String::new() } else { format!(" for {}", ids(&vars["now_for"])) };
            let topic = if topic.is_empty() { ids(&vars["agreed_for"]) } else { topic.into() };
            format!("1 {topic}: {} > {}{whole}", short(&vars["agreed"]), short(&vars["now"]))
        }
        Some(2) => format!("2 {topic}: {} > {}", short(&vars["before"]), short(&vars["now"])),
        Some(3) => format!("3 {}: {}", text(&vars["part"], "id"), if vars["own_price"].is_null() { "not included".into() } else { short(&vars["own_price"]) }),
        check => format!("{check:?} {topic}"),
    }
}

/// The answer of the first look. `"offer website"`: the act, and the topic of every number. `{"act", "facts": [[number, topic, is, use,
/// covers, better]], "includes", "use", "new"}`: everything it can say; `new` is the name of a new topic, `kind` its kind when it is no price, and `new` stands for it as a topic.
fn answer(line: &Line, look: &Value) -> Value {
    let numbers: Vec<&str> = line.facts.iter().filter(|fact| is_number(&fact.kind)).map(|fact| fact.id.rsplit('/').next().unwrap_or_default()).collect();
    answer_for(&numbers, &line.shown.text, look)
}

pub fn is_number(kind: &str) -> bool {
    ["amount", "percent", "number", "duration", "date", "month"].contains(&kind)
}

/// The same for the numbers of a line that is asked about (`f1`, `f2`), in their order.
pub fn answer_for(numbers: &[&str], said: &str, look: &Value) -> Value {
    if let Some((act, topic)) = look.as_str().map(|look| look.split_once(' ').unwrap_or((look, "none"))) {
        return super::talk::answer(act, &numbers.iter().map(|f| (*f, topic)).collect::<Vec<_>>());
    }
    let facts = look["facts"].as_array().into_iter().flatten().map(|fact| {
        let number = fact[0].as_u64().and_then(|n| numbers.get(n as usize)).unwrap_or_else(|| panic!("no number {} in {said:?}", fact[0]));
        let word = |at: usize, or: &str| fact[at].as_str().unwrap_or(or).to_string();
        json!({"f": number, "topic": word(1, "none"), "is": word(2, "total"), "use": word(3, "now"), "covers": fact.get(4).cloned().unwrap_or(json!([])), "better": word(5, "unknown")})
    });
    let facts: Vec<Value> = facts.collect();
    let list = |field: &str| look.get(field).cloned().unwrap_or(json!([]));
    let new = look["new"].as_str().map(|name| json!({"key": "new", "kind": look["kind"].as_str().unwrap_or("price"), "names": {"en": name}}));
    json!({"act": text(look, "act"), "use": look["use"].as_str().unwrap_or("now"), "facts": facts, "includes": list("includes"), "open": list("open"), "new_topics": new.into_iter().collect::<Vec<_>>(),
           "asks_me": false, "answer_from": "none"})
}
