//! The shapes of docs/MADAD_CONTRACT.md 1.3.0, sections 4 to 6.4: a line and its facts, a card and its proof, a sentence to say,
//! the deal, the state of the call. Only shapes, no rules, and nothing here needs the rest of this crate: the checks, the
//! relay and the windows use this module alone.
//!
//! `Unknown` stands for a word of a later version. It can be read, so that the rest of the message still counts, and it is never
//! written: whoever passes a message on passes on its text.
//!
//! No type here has `Debug`: all of them hold what people said.

use serde::{Deserialize, Deserializer, Serialize};
use serde_json::{Map, Value};

/// `[from, to)` in UTF-16 units of the exact text it belongs to; whole words, never empty.
pub type Place = [usize; 2];

fn no(v: &bool) -> bool {
    !*v
}

/// A field that is there with `null` is not the same as a field that is not there.
fn present<'de, D: Deserializer<'de>>(d: D) -> Result<Option<Value>, D::Error> {
    Value::deserialize(d).map(Some)
}

// ---- 4.1 the line

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Side {
    Me,
    Them,
    /// One microphone hears everybody: captions only.
    Both,
    #[serde(other, skip_serializing)]
    Unknown,
}

/// The state of a fact, and of a finished line (the worst of its facts). `Moving` is only for a line.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum State {
    Moving,
    Held,
    Clear,
    Checking,
    Ask,
    Unsure,
    NotChecked,
    /// Painted like `Held` and never used.
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Sound {
    Normal,
    Quiet,
    Clipped,
    Gaps,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Line {
    pub id: String,
    pub side: Side,
    pub n: u32,
    pub rev: u32,
    pub state: State,
    pub start_ms: u64,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub end_ms: Option<u64>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub lang: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub dialect: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub speaker: Option<String>,
    #[serde(default, skip_serializing_if = "no")]
    pub echo: bool,
    /// The ear never finished it, so nobody heard how its sentence goes on: a break, a pause, the captions stopped or the call ended.
    /// Nothing in it is `Clear` and nobody uses it, until our user taps one of its values.
    #[serde(default, skip_serializing_if = "no")]
    pub cut: bool,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub sound: Option<Sound>,
    pub ears: u32,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ear2: Option<Ear2>,
    /// Missing while the line is `Moving`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub heard: Option<Heard>,
    pub shown: Shown,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub translation: Option<Translation>,
    pub facts: Vec<Fact>,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Heard {
    pub text: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub conf: Option<f64>,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Ear2 {
    /// How long ear 2 took after the end of the line.
    pub ms: u64,
    /// It heard the same facts and words.
    pub agrees: bool,
    /// Only in test calls and measurements.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub text: Option<String>,
}

// ---- 4.2 what is painted

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Ear {
    Ear1,
    Ear2,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Shown {
    pub text: String,
    /// Whose words these are.
    pub from: Ear,
    /// A fact is written in another way than the ear wrote it: a name as the user's list has it, a coin in its usual form, a "not" that
    /// stood in one word with its neighbour.
    #[serde(default, skip_serializing_if = "no")]
    pub names: bool,
    #[serde(default, skip_serializing_if = "no")]
    pub corrected: bool,
    /// Only while `Moving`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub stable: Option<usize>,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Translation {
    pub lang: String,
    pub text: String,
    pub state: TranslationState,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub stable: Option<usize>,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub doubt: Vec<TranslationDoubt>,
    /// What stood here as finished before another model translated the same line with other words.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub was: Option<String>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum TranslationState {
    Moving,
    Settled,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct TranslationDoubt {
    pub at: Place,
    /// Missing: nobody said it at all.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub fact_id: Option<String>,
}

// ---- 4.3 a fact

/// In a moving line only `id`, `kind`, `state`, `in_shown` and `in_translation` are there.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Fact {
    /// In a result a new fact has none: only the keeper gives ids.
    #[serde(default, skip_serializing_if = "String::is_empty")]
    pub id: String,
    /// One of the 17 kinds of the contract; the first 14 are those of `madad_core::key_facts`.
    pub kind: String,
    /// `Some(Null)`: never said. `None`: not known yet (a moving line).
    #[serde(default, deserialize_with = "present", skip_serializing_if = "Option::is_none")]
    pub value: Option<Value>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub unit: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub per: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub range: Option<Range>,
    #[serde(default, skip_serializing_if = "no")]
    pub soft: bool,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub two_meanings: Vec<String>,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub also: Vec<Also>,
    /// A name's id in the user's own list (`ref` in the message).
    #[serde(default, rename = "ref", skip_serializing_if = "Option::is_none")]
    pub name_id: Option<String>,
    pub state: State,
    /// How many different engines heard this value.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub ears: Option<u32>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub tries: Option<u32>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub in_heard: Option<Place>,
    pub in_shown: Place,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub in_translation: Option<Place>,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub missing: Vec<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub sound: Option<[u64; 2]>,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub readings: Vec<Reading>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub question: Option<Question>,
}

/// "4 to 5 thousand" is one range, not two prices.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Range {
    pub with: String,
    pub end: RangeEnd,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum RangeEnd {
    Low,
    High,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Also {
    pub kind: String,
    pub value: Value,
}

/// `value` missing: heard, but it cannot be read as a number. `Some(Null)`: this ear did not hear it.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Reading {
    /// Only when it is another one than the kind of the fact.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub kind: Option<String>,
    #[serde(default, deserialize_with = "present", skip_serializing_if = "Option::is_none")]
    pub value: Option<Value>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub unit: Option<String>,
    pub text: String,
    pub ears: u32,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Question {
    pub lang: String,
    pub text: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub meaning: Option<Text>,
}

/// Words in one language.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Text {
    pub lang: String,
    pub text: String,
}

// ---- 6.1 a card

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Card {
    pub id: String,
    /// 1 to 9, the table in section 6.1.
    pub check: u8,
    pub level: CardLevel,
    pub title_key: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub topic: Option<Topic>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub vars: Option<Map<String, Value>>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub proof: Option<Vec<Proof>>,
    /// Must stand on every card of check 6 and on every card with a `Rule` proof.
    #[serde(default, skip_serializing_if = "no")]
    pub private: bool,
    /// Its check is not good enough for customers yet: only the people of our trial have this card, and it says "test".
    #[serde(default, skip_serializing_if = "no")]
    pub trial: bool,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_id: Option<String>,
    /// Missing only on a private card on its way to a web page.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub why: Option<Why>,
    /// The keeper fills it in with the recording's clock; the checks may leave it out.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub since_ms: Option<u64>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum CardLevel {
    Amber,
    Red,
    Teal,
    Green,
    #[serde(other, skip_serializing)]
    Unknown,
}

/// The line and the fact it came from. Without `fact_id` the whole line is the reason.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Why {
    pub line_id: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub fact_id: Option<String>,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Topic {
    pub id: String,
    pub names: Names,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Names {
    pub en: String,
    pub ar: String,
    pub ur: String,
}

/// A value on a card or in the deal: as in a fact, or words for what has no number (`kind` is `text`, with `names`).
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Worth {
    pub kind: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub value: Option<Value>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub unit: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub per: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub names: Option<Names>,
}

/// Where it stands: something that opens, plays or can be read.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum Proof {
    ThisCall {
        line_id: String,
        #[serde(default, skip_serializing_if = "Option::is_none")]
        fact_id: Option<String>,
        start_ms: u64,
        end_ms: u64,
        said_by: Side,
        /// Word for word from `shown.text` of that line.
        quote: String,
        quote_lang: String,
    },
    Call(Recording),
    VoiceNote(Recording),
    Document {
        file_id: String,
        name: String,
        #[serde(default, skip_serializing_if = "Option::is_none")]
        page: Option<u32>,
        quote: String,
        quote_lang: String,
        #[serde(default, skip_serializing_if = "Option::is_none")]
        at: Option<String>,
    },
    Rule {
        rule_id: String,
        text: String,
    },
    Calendar {
        country: String,
        date: String,
        #[serde(default, skip_serializing_if = "Option::is_none")]
        names: Option<Names>,
        source: String,
    },
    Web {
        url: String,
        title: String,
        #[serde(default, skip_serializing_if = "Option::is_none")]
        place: Option<String>,
        quote: String,
        checked_at: String,
    },
    User {
        text: String,
        at: String,
        /// Whose yes our user tells us about, when the proof is a yes by hand.
        #[serde(default, skip_serializing_if = "Option::is_none")]
        said_by: Option<Side>,
    },
    #[serde(other, skip_serializing)]
    Unknown,
}

/// An older call or a voice note.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Recording {
    pub recording_id: String,
    pub start_ms: u64,
    pub end_ms: u64,
    pub said_by: Side,
    pub quote: String,
    pub quote_lang: String,
    pub at: String,
    pub playable: bool,
}

// ---- 6.2 a sentence to say

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Say {
    pub id: String,
    pub purpose: Purpose,
    /// At least one of `text`, `note` and `points` is there; `lang` belongs to `text` and to `points`.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub lang: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub text: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub meaning: Option<Text>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub note: Option<Text>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub card_id: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_id: Option<String>,
    /// The command of our user that this sentence answers. Missing: nobody asked for it.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub command_id: Option<String>,
    pub why: Why,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub sources: Vec<Proof>,
    /// Only with `missed`: what was said in the last minute, the oldest first.
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub points: Vec<Point>,
}

/// One thing that was said. It opens its line.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Point {
    pub line_id: String,
    pub text: String,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Purpose {
    Reply,
    ReadBack,
    Answer,
    /// "What did I miss?"
    Missed,
    #[serde(other, skip_serializing)]
    Unknown,
}

// ---- 6.3 the deal of this call

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Agreed {
    pub state: AgreedState,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub agreed_at: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_id: Option<String>,
    pub items: Vec<AgreedItem>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AgreedState {
    None,
    Draft,
    ReadingBack,
    WaitingThem,
    WaitingMe,
    Agreed,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct AgreedItem {
    pub id: String,
    pub version: u32,
    pub topic: Topic,
    /// What both sides said yes to.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub deal: Option<Deal>,
    /// What one side says now.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub offer: Option<Offer>,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Deal {
    pub value: Worth,
    pub proof: Vec<Proof>,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Offer {
    pub value: Worth,
    pub by: Side,
    pub state: OfferState,
    pub proof: Vec<Proof>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum OfferState {
    Proposed,
    ReadBack,
    YesMe,
    YesThem,
    #[serde(other, skip_serializing)]
    Unknown,
}

// ---- 6.4 the state of the call

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct CallState {
    pub contract: String,
    pub state: Moment,
    pub captions: Captions,
    pub checks: Checks,
    /// Why they are paused, when our user is told.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub checks_why: Option<ChecksWhy>,
    /// Whether anybody can write a sentence to say now. Missing means on.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub sentences: Option<Sentences>,
    /// Why not, when our user is told.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub sentences_why: Option<SentencesWhy>,
    /// Whether every problem would be found now: a model looks at the lines, and no check is off for this person. Missing means on.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub looks: Option<Looks>,
    /// When the first translator had no money any more in this call: from there on a simpler one translates alone. Missing: it has not come,
    /// or the first one is there again.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub translator_used_up_ms: Option<u64>,
    /// The time of day at this message's `at_ms`, with offset.
    pub wall: String,
    pub level: Level,
    pub sides: Sides,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file_id: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub pack: Option<Pack>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub recording_id: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub app: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub device: Option<String>,
    /// Where the sound of a side was missing although it was there, the oldest first.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub missing: Option<Vec<MissingSound>>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub message_key: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub vars: Option<Map<String, Value>>,
}

/// The computer lost the sound of this side from here to there. Nobody knows what was said meanwhile.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct MissingSound {
    pub side: Side,
    pub start_ms: u64,
    pub end_ms: u64,
    /// For a part of it nobody can say whether anything is missing: it is as long as it can be.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub maybe: bool,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Moment {
    Before,
    Live,
    Paused,
    /// The recording ended; the agreement and the last results still come.
    After,
    /// The last message of the call.
    Ended,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Captions {
    On,
    Reconnecting,
    Off,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Checks {
    On,
    Paused,
    Off,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Sentences {
    On,
    Off,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ChecksWhy {
    /// This call has had as many as it may. It ends when the checks are on again.
    UsedUp,
    /// The server has no checks and no translation for the language of this call yet. It ends when the checks are on again.
    Language,
    /// Nobody knows the language of this call yet, and until then the server has no checks and no translation for it.
    LanguageUnknown,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum SentencesWhy {
    /// This call has had as many as it may. It stays so until the call ends.
    UsedUp,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Looks {
    On,
    /// The second ear goes on, so this is not `checks: paused`. Only the plainest prices are compared.
    Off,
    #[serde(other, skip_serializing)]
    Unknown,
}

/// How often help comes.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Level {
    Captions,
    Needed,
    EveryLine,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Sides {
    pub me: SideOf,
    pub them: SideOf,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct SideOf {
    pub lang: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub name: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub tz: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub country: Option<String>,
    /// An `id` of services/madad-days/data/cities.json: in one time zone the sun does not set at the same time.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub city: Option<String>,
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Pack {
    pub state: PackState,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub read: Option<u32>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub of: Option<u32>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum PackState {
    None,
    Reading,
    Ready,
    #[serde(other, skip_serializing)]
    Unknown,
}

#[cfg(test)]
mod tests {
    use serde::de::DeserializeOwned;
    use serde_json::json;

    use super::*;

    #[test]
    fn a_word_of_a_later_version_can_be_read_and_never_written() {
        fn check<T: DeserializeOwned + Serialize + PartialEq>(unknown: T, word: Value) {
            let read: T = serde_json::from_value(word).expect("it can be read");
            assert!(read == unknown && serde_json::to_string(&read).is_err());
        }
        let word = || json!("made_up");
        check(Side::Unknown, word());
        check(State::Unknown, word());
        check(Sound::Unknown, word());
        check(Ear::Unknown, word());
        check(TranslationState::Unknown, word());
        check(RangeEnd::Unknown, word());
        check(CardLevel::Unknown, word());
        check(Purpose::Unknown, word());
        check(AgreedState::Unknown, word());
        check(OfferState::Unknown, word());
        check(Moment::Unknown, word());
        check(Captions::Unknown, word());
        check(Checks::Unknown, word());
        check(Level::Unknown, word());
        check(PackState::Unknown, word());
        check(Proof::Unknown, json!({"kind": "made_up", "text": "x"}));
    }
}
