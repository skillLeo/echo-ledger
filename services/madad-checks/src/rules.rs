//! Check 6: our user's own rules. They are private: no question to a model, no sentence, no count, no error and no card that is
//! not private ever holds one. So only this module can look into a rule, and nothing can print one.

use madad_record::record::Worth;
use serde_json::Value;

use crate::checks::{Case, Found};
use crate::pack::{self, TopicKind, text, topic_kind};

/// One rule of the file. All its fields are closed: other modules can only carry it.
pub(crate) struct Rule {
    id: String,
    /// `None`: it is about the whole file.
    topic: Option<String>,
    kind: TopicKind,
    /// `at_least`, `at_most` or `never`.
    op: &'static str,
    /// `never` has none.
    limit: Option<Worth>,
    /// As our user wrote it, for his own private card only.
    text: String,
}

impl Rule {
    pub fn read(entry: &Value) -> Option<Self> {
        let op = ["at_least", "at_most", "never"].into_iter().find(|op| entry["op"] == **op)?;
        let limit = pack::worth(&entry["value"]);
        if op != "never" && limit.is_none() {
            return None;
        }
        Some(Rule { id: text(entry, "id")?, topic: text(entry, "topic"), kind: topic_kind(&entry["kind"])?, op, limit, text: text(entry, "text")? })
    }
}

/// What the check remembers in one call.
#[derive(Default)]
pub(crate) struct Rules;

impl Rules {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {}

    pub fn check(&mut self, _case: &Case) -> Found {
        Found::default()
    }
}
