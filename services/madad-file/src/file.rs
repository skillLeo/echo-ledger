use std::fmt;
use std::sync::atomic::{AtomicU64, Ordering};

/// The number of the newest choice, of all calls together: so nothing made for one call opens in another one.
static NEWEST: AtomicU64 = AtomicU64::new(0);

/// One choice of a file, or of none.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub struct Choice(u64);

impl Choice {
    fn next() -> Self {
        Choice(NEWEST.fetch_add(1, Ordering::Relaxed) + 1)
    }

    /// Something that was made while this file was open.
    pub fn with<T>(self, what: T) -> For<T> {
        For { choice: self, what }
    }
}

/// Something that was made for one choice of a file. Only [`OpenFile`] can read it.
#[must_use]
pub struct For<T> {
    choice: Choice,
    what: T,
}

/// Prints the number alone, whatever it holds: that comes from a person's file.
impl<T> fmt::Debug for For<T> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("For").field("choice", &self.choice).finish_non_exhaustive()
    }
}

/// What may be written to a log.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Counts {
    /// How often the file became another one, or none.
    pub changes: u64,
    /// What was made for an earlier choice and thrown away.
    pub late: u64,
}

/// A file that the server allows, and which of its choices it is (`file_id` and `file_v` of a ticket).
#[derive(Clone, PartialEq, Eq)]
struct Allowed {
    file_id: String,
    version: u64,
}

/// The file that one call has open.
///
/// Two sides have to agree. The app says whom our user picked (`call.state`), and the server says in the call's ticket whose
/// file this call may have. They come in either order. As soon as one of them names another person, the old file is closed.
/// The new one is open when both name it. In between, and when the server refuses, the call goes on without a file.
pub struct OpenFile {
    picked: Option<String>,
    allowed: Option<Allowed>,
    /// The number of the newest ticket.
    ticket: Option<u64>,
    open: Option<Allowed>,
    choice: Choice,
    counts: Counts,
}

/// No id: it leads to a person.
impl fmt::Debug for OpenFile {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("OpenFile").field("choice", &self.choice).field("counts", &self.counts).finish_non_exhaustive()
    }
}

impl Default for OpenFile {
    fn default() -> Self {
        Self::new()
    }
}

impl OpenFile {
    /// A call without a file. That is a choice too.
    pub fn new() -> Self {
        OpenFile { picked: None, allowed: None, ticket: None, open: None, choice: Choice::next(), counts: Counts::default() }
    }

    // ---- what changes it. `true`: the file is another one now, or none, and all of the old one has to go

    /// `file_id` of every `call.state`.
    #[must_use = "when it is true, everything of the old file has to go"]
    pub fn picked(&mut self, file_id: Option<&str>) -> bool {
        self.picked = file_id.map(str::to_owned);
        self.agree()
    }

    /// Every ticket of the call: its number `n`, and its `file_id` with `file_v` when it has them. One that is not newer than
    /// the last one changes nothing: it was overtaken on its way.
    #[must_use = "when it is true, everything of the old file has to go"]
    pub fn ticket(&mut self, n: u64, file: Option<(&str, u64)>) -> bool {
        if self.ticket.is_some_and(|newest| n <= newest) {
            return false;
        }
        self.ticket = Some(n);
        self.allowed = file.map(|(file_id, version)| Allowed { file_id: file_id.to_owned(), version });
        self.agree()
    }

    /// The server does not give the file any more (`404` for its pack): it was deleted, or our user may not see it now. Only a
    /// newer ticket brings one back. `asked` is the choice the request was made for: a late no to the old file says nothing
    /// about the new one.
    #[must_use = "when it is true, everything of the old file has to go"]
    pub fn taken_away(&mut self, asked: Choice) -> bool {
        if asked != self.choice {
            self.counts.late += 1;
            return false;
        }
        self.allowed = None;
        self.agree()
    }

    fn agree(&mut self) -> bool {
        let both = self.allowed.as_ref().filter(|allowed| self.picked.as_ref() == Some(&allowed.file_id));
        if both == self.open.as_ref() {
            return false;
        }
        self.open = both.cloned();
        self.choice = Choice::next();
        self.counts.changes += 1;
        true
    }

    // ---- what is open now

    /// The open file. This, and not what the app says, is what the checks, the deals and the record of the call are told.
    pub fn file_id(&self) -> Option<&str> {
        self.open.as_ref().map(|open| open.file_id.as_str())
    }

    /// Taken when a request is made, for its answer. Not when the answer is there: the file may be another one by then.
    pub fn choice(&self) -> Choice {
        self.choice
    }

    // ---- what was made for a file

    /// What it holds, if it was made for the file that is open now. Otherwise it is gone, and counted.
    pub fn open<T>(&mut self, made: For<T>) -> Option<T> {
        let is_now = made.choice == self.choice;
        self.counts.late += u64::from(!is_now);
        is_now.then_some(made.what)
    }

    /// The same for something that is used again and again, like a pack.
    pub fn read<'a, T>(&self, made: &'a For<T>) -> Option<&'a T> {
        (made.choice == self.choice).then_some(&made.what)
    }

    /// Throws away what waits and was made for an earlier choice, for example the results kept for the next connection.
    pub fn keep<T>(&mut self, waiting: &mut Vec<For<T>>) {
        let before = waiting.len();
        waiting.retain(|made| made.choice == self.choice);
        self.counts.late += (before - waiting.len()) as u64;
    }

    /// For the log: no id and no word of a file.
    pub fn counts(&self) -> Counts {
        self.counts
    }
}
