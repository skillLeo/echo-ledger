//! Check 5: a promise that was not kept. Here stands how a promise is read from the pack; the check itself comes later.

use madad_record::record::{Names, Side};
use serde_json::Value;

use crate::card::Proofs;
use crate::checks::{Case, Found};
use crate::known::Known;
use crate::line::Seen;
use crate::pack::{self, text};

/// An open promise of the file.
pub(crate) struct Promise {
    pub id: String,
    pub by: Side,
    pub what: Names,
    /// `2026-12-08`, worked out on the day it was said.
    pub due: String,
    /// How often it was promised.
    pub times: Option<u32>,
    /// Without one nothing tells when somebody speaks about it.
    pub topic: Option<String>,
    pub proof: Proofs,
}

impl Promise {
    pub fn read(entry: &Value) -> Option<Self> {
        Some(Promise {
            id: text(entry, "id")?,
            by: match entry["by"].as_str()? {
                "me" => Side::Me,
                "them" => Side::Them,
                _ => return None,
            },
            what: pack::names(&entry["what"])?.0,
            due: text(entry, "due")?,
            times: entry["times"].as_u64().and_then(|times| times.try_into().ok()),
            topic: text(entry, "topic"),
            proof: pack::proofs(&entry["proof"])?,
        })
    }
}

/// What the check remembers in one call.
#[derive(Default)]
pub(crate) struct Promises;

impl Promises {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {}

    /// Whether this line needs the first look because of a promise.
    pub fn asks(&self, _known: &Known, _seen: &Seen) -> bool {
        false
    }

    pub fn check(&mut self, _case: &Case) -> Found {
        Found::default()
    }
}
