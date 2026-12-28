//! A call from a file through the checks: `madad-checks pack.json < call.jsonl`.
//!
//! In comes one message a line, as the contract has them: `{"type": "call.state", "at_ms": 0, "data": {…}}`. Of the others these
//! count: every `line.…` and `fact.…`, `agreed.changed`, `check.card` (our user can see it now), `card.not_important`, `card.wrong`,
//! `card.close` and `card.day`. A pack is used while its file is the open one.
//!
//! Out goes one line for each thing: `card`, `gone`, `said`, `unsaid`, or `question`, what the first look is asked. Its answer comes
//! in as `{"type": "look", "data": {"question": …, "answer": {…}}}`, with the `id` of the question. `answer: null` says that
//! none comes. At the end stand the `counts`.

use std::io::{BufRead, Write};
use std::process::ExitCode;

use madad_checks::{Checks, Look, LookId, Out, Pack, Step, Tap};
use madad_record::record::Line;
use serde::de::DeserializeOwned;
use serde_json::{Value, json};

fn main() -> ExitCode {
    let packs: Result<Vec<String>, _> = std::env::args().skip(1).map(std::fs::read_to_string).collect();
    let Ok(packs) = packs else {
        eprintln!("A pack cannot be read. madad-checks [pack.json …] < call.jsonl");
        return ExitCode::from(2);
    };
    let mut call = Call { checks: Checks::new(), packs, asked: Vec::new() };
    let mut out = std::io::stdout().lock();
    for (n, line) in std::io::stdin().lock().lines().enumerate() {
        // What was said is never printed as an error, only where it stands.
        let told = line.ok().and_then(|line| if line.trim().is_empty() { Some(Vec::new()) } else { call.hear(&serde_json::from_str(&line).ok()?) });
        let Some(told) = told else {
            eprintln!("Line {} is no message that the checks can read.", n + 1);
            return ExitCode::from(1);
        };
        if told.iter().any(|told| writeln!(out, "{told}").is_err()) {
            return ExitCode::from(1);
        }
    }
    let counts = json!({"counts": call.checks.counts()});
    if writeln!(out, "{counts}").is_err() { ExitCode::from(1) } else { ExitCode::SUCCESS }
}

struct Call {
    checks: Checks,
    packs: Vec<String>,
    asked: Vec<LookId>,
}

fn read<T: DeserializeOwned>(value: &Value) -> Option<T> {
    serde_json::from_value(value.clone()).ok()
}

impl Call {
    /// `None`: nobody can read it.
    fn hear(&mut self, message: &Value) -> Option<Vec<Value>> {
        let data = &message["data"];
        let card = || data["card_id"].as_str();
        let mut looks = Vec::new();
        // The first line of a story call says only what the file is.
        let Some(kind) = message.get("type") else { return Some(Vec::new()) };
        let out = match kind.as_str()? {
            "call.state" => {
                let mut out = self.checks.state(&read(data)?, message["at_ms"].as_u64()?);
                for pack in &self.packs {
                    let (again, more) = self.checks.pack(self.checks.pick(), Pack::read(pack).ok()?);
                    looks.extend(again);
                    out.extend(more);
                }
                out
            }
            "agreed.changed" => self.checks.deal(&read(data)?),
            "line.gone" => self.checks.line_gone(data["line_id"].as_str()?),
            "check.card" => {
                self.checks.shown(data["card"]["id"].as_str()?);
                Vec::new()
            }
            "card.not_important" => self.checks.tap(card()?, Tap::NotImportant),
            "card.wrong" => self.checks.tap(card()?, Tap::Wrong),
            "card.close" => self.checks.tap(card()?, Tap::Close),
            "card.day" => self.checks.day(card()?, data["date"].as_str()?),
            "look" => {
                let id = self.asked.get(usize::try_from(data["question"].as_u64()?).ok()?)?;
                if data["answer"].is_null() { self.checks.no_look(id) } else { self.checks.look(id, Look::new(data["answer"].clone())) }
            }
            kind if kind.starts_with("line.") || kind.starts_with("fact.") => {
                let (step, out) = self.checks.line(&read::<Line>(&data["line"])?);
                if let Step::Look(id) = step {
                    looks.push(id);
                }
                out
            }
            _ => Vec::new(),
        };
        looks.extend(self.checks.ask_again());
        let mut told: Vec<Value> = out.iter().map(|out: &Out| serde_json::to_value(out).ok()).collect::<Option<_>>()?;
        for id in looks {
            let Some(asked) = self.checks.question(&id) else { continue };
            let part = |text: String| serde_json::from_str::<Value>(&text).ok();
            let before: Vec<Value> = asked.topics().iter().chain(asked.lines()).cloned().map(part).collect::<Option<_>>()?;
            told.push(json!({"question": {"id": self.asked.len(), "line_id": id.line_id, "file": part(asked.file())?, "before": before, "call": part(asked.call())?}}));
            self.asked.push(id);
        }
        Some(told)
    }
}
