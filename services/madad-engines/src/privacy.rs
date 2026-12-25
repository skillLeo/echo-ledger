//! What a company does with a clip, and whose sound may go there. Every engine's row answers four questions: how long
//! the company keeps a clip, whether it trains on it, how the copy is deleted, and whether our privacy page names it. An
//! engine with one answer missing hears test sound only.

use serde::{Deserialize, Serialize};

/// How long a company has a clip or its words after it has answered.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Keeps {
    Nothing,
    /// At most this many days, in logs or for its own checks, and nobody can delete it earlier.
    Days(u16),
    /// Until it is deleted, and in backups at most this many days longer.
    UntilDeleted { then_days: u16 },
}

/// How a copy is deleted ([`crate::copies`]).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Deletes {
    /// There is no copy, or none that a customer of the company can delete.
    Nothing,
    /// Each copy by its id, right after use. One that a restart of our server forgot stays: the company has no call that
    /// lists the copies, or the driver does not use it.
    AfterUse,
    /// The same, and a forgotten one is found and deleted later ([`crate::engine::Driver::kept_copies`]).
    AfterUseAndForgotten,
}

/// The four answers. One that nobody has read on the company's own page, or that is still open, is `None`.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
pub struct Privacy {
    pub keeps: Option<Keeps>,
    /// Whether it trains its models on a clip. For a company that does until it is told not to, this is the answer once
    /// it was told ([`crate::Info::trains_unless_opted_out`]).
    pub trains: Option<bool>,
    pub deletes: Option<Deletes>,
    /// Our privacy page names the company, and what it says there is true of a clip.
    pub on_our_page: bool,
}

impl Privacy {
    /// Nothing is known yet.
    pub const UNKNOWN: Privacy = Privacy { keeps: None, trains: None, deletes: None, on_our_page: false };

    /// Whether customers' sound may go there.
    pub fn is_settled(&self) -> bool {
        self.keeps.is_some() && self.trains == Some(false) && self.deletes.is_some() && self.on_our_page
    }
}

/// Whose voices are in the clips.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Sound {
    /// Real calls. The usual one, so that nobody gets the other by leaving it out.
    #[default]
    Customers,
    /// Invented sound, or sound the speaker has allowed for tests.
    Test,
}
