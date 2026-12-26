//! Agreed in the call (docs/MADAD_CONTRACT.md, section 6.3): which points stand, what is read back, and when both sides
//! said yes. README.md shows the interface and the table of states.
//!
//! A wrong "agreed" is worse than a missed one. So every rule here asks for proof of a yes, never for proof against it.
//!
//! No clock, no thread, no network, no logging: the caller says what time it is. No type that holds words, names or
//! values has `Debug`:
//!
//! ```compile_fail
//! fn prints<T: std::fmt::Debug>() {}
//! prints::<madad_agreed::Out>();
//! ```
//! ```compile_fail
//! fn prints<T: std::fmt::Debug>() {}
//! prints::<madad_agreed::Said>();
//! ```

#![forbid(unsafe_code)]

mod answer;
mod deals;
mod forms;
mod lines;
mod proof;
mod value;
mod words;

pub use deals::{Deals, Event, next};
pub use proof::{by_hand, said_by};

use madad_record::input::{Away, FromChecks, FromDeal};
use madad_record::record::{Card, Deal, Offer, Side, Topic, Worth};
use serde::{Deserialize, Deserializer, Serialize};
use serde_json::Value;

/// The two clocks at this moment.
#[derive(Clone, Copy)]
pub struct Now<'a> {
    /// The clock of the recording.
    pub ms: u64,
    /// The time of day with its offset, for `agreed_at` and for what our user confirms by hand.
    pub wall: &'a str,
}

/// What a side said for a topic in a line (docs/MADAD_CHECKS.md, `Out::Said`).
#[derive(Clone, Serialize, Deserialize)]
pub struct Said {
    pub line_id: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub fact_id: Option<String>,
    pub side: Side,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub speaker: Option<String>,
    pub topic: Topic,
    pub value: Worth,
    /// A real question ("can it be the fifteenth?"). It is no offer.
    #[serde(default)]
    pub asked: bool,
}

/// What the checks give out about a line.
#[derive(Clone, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
#[allow(
    clippy::large_enum_variant,
    reason = "only a few of them exist at a time"
)]
pub enum News {
    Said(Said),
    /// All of this line counts no more.
    Unsaid(String),
}

/// A point the person's file knows before anybody speaks.
#[derive(Clone, Serialize, Deserialize)]
pub struct FilePoint {
    pub topic: Topic,
    /// 0 while nothing is agreed.
    #[serde(default)]
    pub version: u32,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub deal: Option<Deal>,
    /// What only stands in our own quotation.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub offer: Option<Offer>,
}

/// A point of the deal as the app has it: which one it is, and how often both sides agreed on it.
#[derive(Clone, PartialEq, Deserialize)]
pub struct KnownPoint {
    pub id: String,
    pub version: u32,
    pub topic: Topic,
    /// The yes of the other side that its deal stands on, by name: their line, or the time of one that our user confirmed by
    /// hand. `None`: nothing is agreed of it in this call.
    #[serde(default, rename = "deal", deserialize_with = "their_yes")]
    pub yes: Option<String>,
}

/// Nothing else is read of a deal that somebody else says, and never its value. A deal in another form has no yes here, and
/// the points beside it count all the same.
fn their_yes<'de, D: Deserializer<'de>>(from: D) -> Result<Option<String>, D::Error> {
    let deal = Option::<Value>::deserialize(from)?;
    // Their yes is the last one of a proof (contract, section 6.3).
    let proof = deal.as_ref().and_then(|deal| deal["proof"].as_array());
    let Some(last) = proof.and_then(|proof| proof.last()) else {
        return Ok(None);
    };
    let name = match (last["said_by"].as_str(), last["kind"].as_str()) {
        (Some("them"), Some("this_call")) => last["line_id"].as_str().filter(|id| is_line_of_them(id)),
        (Some("them"), Some("user")) => last["at"].as_str().filter(|at| is_time(at)),
        _ => None,
    };
    Ok(name.map(str::to_string))
}

/// `them-7`: the server takes no other form.
fn is_line_of_them(id: &str) -> bool {
    let number = id.strip_prefix("them-").unwrap_or_default();
    (1..=9).contains(&number.len()) && number.bytes().all(|byte| byte.is_ascii_digit())
}

/// `2027-01-05T11:19:50+03:00`, with parts of a second or without: neither does it take another time.
fn is_time(at: &str) -> bool {
    let is_like = |text: &str, form: &str| {
        let same = |(byte, of_form): (u8, u8)| byte == of_form || (of_form == b'0' && byte.is_ascii_digit());
        text.len() == form.len() && text.bytes().zip(form.bytes()).all(same)
    };
    let Some((clock, mut zone)) = at.split_at_checked(19) else {
        return false;
    };
    if let Some(parts) = zone.strip_prefix('.') {
        zone = parts.trim_start_matches(|c: char| c.is_ascii_digit());
        if !(1..=6).contains(&(parts.len() - zone.len())) {
            return false;
        }
    }
    let is_zone = zone == "Z" || is_like(zone, "+00:00") || is_like(zone, "-00:00");
    is_like(clock, "0000-00-00T00:00:00") && is_zone
}

/// The whole deal, for the app and for whoever saves it.
#[derive(Clone)]
pub struct Changed {
    pub deal: FromDeal,
    /// The ids of the points with an agreement of this call that was made here.
    pub made_here: Vec<String>,
    /// What the app had before this relay was there ([`Deals::goes_on`]). Nobody knows here what it was. The server may have an
    /// older value than the app, so each says its version and its yes, and one that is known to be older there is not among
    /// them: better nothing agreed there than a wrong number. One without a yes is not agreed in this call as the app has it.
    pub before: Vec<KnownPoint>,
}

/// One frozen point of a read back: all that the sentence to say needs.
#[derive(Clone)]
pub struct ReadPoint {
    pub item_id: String,
    pub topic: Topic,
    pub value: Worth,
}

#[derive(Clone)]
#[allow(
    clippy::large_enum_variant,
    reason = "only a few of them exist at a time"
)]
pub enum Out {
    /// The whole deal, each time something in it changed (`agreed.changed`).
    Changed(Changed),
    /// The green card, once for each time the state becomes `agreed`.
    Card(FromChecks<Card>),
    /// The green card is not true any more. It leaves before the deal changes.
    Gone(Away),
    /// A read back begins: the frozen points, and the ids of the points that have no clear value and stay out.
    ReadBack {
        points: Vec<ReadPoint>,
        left_out: Vec<String>,
    },
    /// Nothing can be read back: no point has a clear value that is still open.
    NothingToRead { left_out: Vec<String> },
    /// Without a file nobody knows whose agreement this is: ask our user first.
    WhoseCall,
}
