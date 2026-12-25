//! "Try a sentence" (docs/MADAD_API.md, MM-15): what our user would see in a call if the other side said this. The server asks
//! (`POST /v1/madad/try`), with the pack of the file and the words our user typed. The answer is the card of a call, or that
//! it stays quiet.
//!
//! From the line to the card it is the way of a call: [`CallChecks`], with the switches, the room at the company and the rules
//! of every call. Only the sound is missing. Typed words are heard right, so every fact of them is clear.
//!
//! It is no call: it has money of its own, and what it cost goes back to the server with the answer. Nothing of it is kept, and
//! no word of it is in a log, an error or a `Debug` text.

use std::fmt;
use std::sync::Arc;
use std::time::Duration;

use madad_checks::Pack;
use madad_core::key_facts::guess_lang;
use madad_core::names::{NameIn, NameList};
use madad_record::facts::{HeardLine, finished};
use madad_record::keeper::rank_of_card;
use madad_record::record::{Card, Heard, Line, Side, SideOf, State};
use serde::{Deserialize, Serialize};
use serde_json::value::RawValue;
use serde_json::{Value, json};
use tokio::time::{Instant, timeout_at};

use super::pack::{Brought, Whose};
use super::run::{CallChecks, Kit, Say};
use super::used::Kinds;
use crate::hearing::money::Money;

pub const PATH: &str = "/v1/madad/try";
/// A pack has at most 256 KiB (docs/MADAD_PACK.md). The rest is room for the sentence and the two sides.
pub const MOST_BYTES: usize = 288 * 1024;
/// More than anybody says before the other side answers.
pub const MOST_LETTERS: usize = 300;
/// Beside the calls, which come first.
pub const TRIES_AT_ONCE: usize = 8;
/// So many bodies are read at once. Whose they are is only known when all of a body is there.
pub const READ_AT_ONCE: usize = 32;
/// What one question may cost at most, in US cents.
const MOST_CENTS: u64 = 3;
/// In a call there is no time for a second question. Here nobody is talking.
const ASKS: usize = 2;
/// Every question ends by its own clock long before this.
const LONGEST: Duration = Duration::from_secs(5);
/// What stands in place of a call's id on the line about the money. No call has it.
const NO_CALL: &str = "try";
const CONTRACT: &str = "1.3.0";
const START_MS: u64 = 1_000;
const END_MS: u64 = 2_000;

#[derive(Deserialize)]
struct Asked<'a> {
    text: String,
    #[serde(borrow)]
    pack: &'a RawValue,
    /// The time of day where our user is, with offset.
    wall: String,
    me: SideOf,
    them: SideOf,
}

/// Why there is no answer at all.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum NoTry {
    /// No sentence, or no pack that can be read.
    Unreadable,
    /// Too many are tried at this moment.
    Busy,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Answer {
    Card,
    /// It was looked at, and there is nothing to say about it.
    Quiet,
    /// The model gave no answer that can be used. In a call it would stay quiet; here our user hears why.
    NotChecked,
}

impl fmt::Debug for Tried {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Tried").field("answer", &self.answer).field("micro_usd", &self.micro_usd).finish_non_exhaustive()
    }
}

#[derive(Serialize)]
pub struct Tried {
    pub answer: Answer,
    /// As in `check.card`.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub card: Option<Value>,
    /// What it cost, in millionths of a US dollar.
    pub micro_usd: u64,
}

pub(crate) async fn sentence(kit: &Arc<Kit>, asked: &[u8]) -> Result<Tried, NoTry> {
    let asked: Asked = serde_json::from_slice(asked).map_err(|_| NoTry::Unreadable)?;
    let text = asked.text.trim();
    if text.is_empty() || text.chars().count() > MOST_LETTERS {
        return Err(NoTry::Unreadable);
    }
    // The names are a list of their own here. In a call the recording app has them.
    let names = names(asked.pack, &asked.me.lang).ok_or(NoTry::Unreadable)?;
    let line = line(text, &names);
    let _place = kit.tries.try_acquire().map_err(|_| NoTry::Busy)?;
    let mut micro_usd = 0;
    for _ in 0..ASKS {
        let pack = Pack::read(asked.pack.get()).map_err(|_| NoTry::Unreadable)?;
        let once = once(kit, &asked, &line, pack).await;
        micro_usd += once.micro_usd;
        if once.card.is_some() || once.is_sure {
            let answer = if once.card.is_some() { Answer::Card } else { Answer::Quiet };
            return Ok(Tried { answer, card: once.card, micro_usd });
        }
    }
    Ok(Tried { answer: Answer::NotChecked, card: None, micro_usd })
}

struct Once {
    card: Option<Value>,
    is_sure: bool,
    micro_usd: u64,
}

/// A call of one line.
async fn once(kit: &Arc<Kit>, asked: &Asked<'_>, line: &Line, pack: Pack) -> Once {
    let money = Money::of(MOST_CENTS);
    let whose = Whose { call: NO_CALL.into(), person: String::new(), workspace: String::new() };
    let mut checks = CallChecks::new(kit.clone(), whose, money.clone(), Kinds::default());
    let file_id = pack.file_id().to_owned();
    let them = SideOf { lang: line.lang.clone().unwrap_or_else(|| asked.them.lang.clone()), ..asked.them.clone() };
    let state = json!({"contract": CONTRACT, "state": "live", "captions": "on", "checks": "on", "wall": asked.wall, "level": "needed",
                       "file_id": file_id, "sides": {"me": asked.me, "them": them}});
    let now = Instant::now();
    checks.allow(true);
    checks.message(&message("call.state", &state), 0, now);
    checks.file(Some(&file_id));
    // Nobody sees a sentence of a trial, so none is written, and nobody asks for an answer: they need no text.
    checks.brought(Brought::Pack(Box::new(pack), None, Box::from("")));
    checks.message(&message("line.settled", &json!({"line": line})), END_MS, now);
    while checks.is_asking() {
        let Ok(answered) = timeout_at(now + LONGEST, checks.next()).await else { break };
        checks.answered(answered);
    }
    let mut cards: Vec<Card> = Vec::new();
    while let Some(said) = checks.next_to_say() {
        if let Say::Card(data) = said {
            cards.extend(data.get("item").and_then(|card| Card::deserialize(card).ok()));
        }
    }
    // One line may bring several. This is the one that the app would show first.
    let card = cards.into_iter().min_by_key(rank_of_card).and_then(|card| serde_json::to_value(card).ok());
    let is_sure = !checks.is_asking() && checks.is_sure();
    // A question that is still on its way is paid when it is dropped.
    drop(checks);
    Once { card, is_sure, micro_usd: money.used() }
}

fn message(kind: &str, data: &Value) -> Vec<u8> {
    json!({"type": kind, "data": data}).to_string().into_bytes()
}

/// The names of the pack, each first in our user's own letters. `None`: the pack cannot be read.
fn names(pack: &RawValue, mine: &str) -> Option<NameList> {
    #[derive(Deserialize)]
    struct Named {
        #[serde(default)]
        names: Vec<Value>,
    }
    let read = |name: &Value| {
        let word = |field: &str| name.get(field).and_then(Value::as_str).filter(|word| !word.is_empty()).map(str::to_owned);
        let mut forms: Vec<String> = Vec::new();
        for form in [mine, "en", "ar", "ur"].into_iter().filter_map(word) {
            if !forms.contains(&form) {
                forms.push(form);
            }
        }
        Some(NameIn { id: word("id")?, kind: word("kind"), forms }).filter(|name| !name.forms.is_empty())
    };
    let named: Named = serde_json::from_str(pack.get()).ok()?;
    Some(NameList::new(&named.names.iter().filter_map(read).collect::<Vec<_>>()))
}

/// What a call makes of these words when both ears have heard them.
fn line(text: &str, names: &NameList) -> Line {
    let id = "them-1";
    let lang = guess_lang(text);
    let (shown, mut facts) = finished(&HeardLine { text, lang, start_ms: START_MS, end_ms: END_MS, words: &[] }, names);
    let ids: Vec<String> = (1..=facts.len()).map(|n| format!("{id}/f{n}")).collect();
    for (fact, own) in facts.iter_mut().zip(&ids) {
        (fact.id, fact.state) = (own.clone(), State::Clear);
        // The other end of "four to five thousand" is named by its place in the list until the facts have ids.
        if let Some(range) = &mut fact.range
            && let Some(other) = range.with.strip_prefix('#').and_then(|at| ids.get(at.parse::<usize>().ok()?))
        {
            range.with.clone_from(other);
        }
    }
    Line {
        id: id.into(),
        side: Side::Them,
        n: 1,
        rev: 1,
        state: State::Clear,
        start_ms: START_MS,
        end_ms: Some(END_MS),
        lang: Some(lang.into()),
        dialect: None,
        speaker: None,
        echo: false,
        cut: false,
        sound: None,
        ears: 2,
        ear2: None,
        heard: Some(Heard { text: text.into(), conf: None }),
        shown,
        translation: None,
        facts,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn pack(json: &str) -> Box<RawValue> {
        RawValue::from_string(json.into()).expect("JSON")
    }

    #[test]
    fn every_fact_of_a_typed_sentence_is_clear_and_the_ends_of_a_range_know_each_other() {
        let line = line("The website is 4,000 to 5,000 riyals.", &NameList::new(&[]));
        assert_eq!(line.facts.len(), 2);
        assert!(line.facts.iter().all(|fact| fact.state == State::Clear));
        let ids: Vec<&str> = line.facts.iter().map(|fact| fact.id.as_str()).collect();
        assert_eq!(ids, ["them-1/f1", "them-1/f2"]);
        let with: Vec<&str> = line.facts.iter().filter_map(|fact| fact.range.as_ref()).map(|range| range.with.as_str()).collect();
        assert!(!with.is_empty() && with.iter().all(|with| ids.contains(with)), "{with:?}");
    }

    #[test]
    fn the_language_is_that_of_the_words() {
        for (text, lang) in [("The website is 4,000 riyals.", "en"), ("الموقع بأربعة آلاف ريال", "ar"), ("ویب سائٹ کے چار ہزار ریال ہوں گے", "ur")] {
            assert_eq!(line(text, &NameList::new(&[])).lang.as_deref(), Some(lang), "{text}");
        }
    }

    #[test]
    fn the_names_of_the_pack_are_known_and_a_pack_without_any_can_be_read() {
        assert!(names(&pack(r#"{"names": [{"id": "n-1", "kind": "person", "en": "James"}, {"id": "n-2"}, 7]}"#), "ar").is_some());
        assert!(names(&pack("{}"), "en").is_some());
        assert!(names(&pack("7"), "en").is_none());
    }
}
