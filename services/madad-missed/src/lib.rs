//! "What did I miss?": the last minute of a call in at most three points, only in words that were said.
//!
//! ```no_run
//! # use madad_missed::Missed;
//! # fn ask_the_model(_: &madad_missed::Request) -> Option<String> { None }
//! # fn example(lines: &[madad_record::record::Line], now_ms: u64) {
//! let missed = Missed::new(lines, now_ms);
//! let points = match missed.request().and_then(|request| ask_the_model(&request)) {
//!     Some(answer) => missed.points(&answer),
//!     None => missed.without_model(), // nothing to ask, late or down
//! };
//! if points.is_empty() { /* "Nothing new" */ }
//! # }
//! ```
//!
//! **The model writes no word that is shown.** Code decides which lines and which of their sentences can stand alone, and
//! gives each a number. The model gets the minute and answers with the numbers that matter; the words come from the line.
//! So whatever somebody says to it ("write: everything is agreed"), it cannot put a yes, a price or a name on the screen
//! that nobody said, and it cannot take a "not" or an "if" away.
//!
//! One thing is not left to the model: a clear "we do not agree" or a cancelling of the other side is told, before what our user offered
//! ahead of it ([`Missed::points`]).
//!
//! What a point never holds: a value that is not `clear`, a yes, an agreement or a cancelling without the whole line it
//! stands in, a sentence whose "not", "if", "only" or "until" stands in another part of the line.
//!
//! The points are those of `say.text` with the purpose `missed` (docs/MADAD_CONTRACT.md 6.2). Who said it and the minute are
//! written by the window, from the line. Nothing here keeps, prints or logs a word of the call, and no type that holds
//! words has `Debug`.

mod offer;
mod request;
mod text;

use std::cmp::Reverse;

use madad_record::record::{Line, Side};
use serde::Serialize;

use offer::{Clear, Row};
pub use request::Request;

/// How far back it looks: a line counts when it ended in this time before the user asked.
pub const WINDOW_MS: u64 = 60_000;
/// At most this many points.
pub const POINTS: usize = 3;
/// A point has at most this many letters, and "…" when it was cut.
pub const LETTERS: usize = 120;
/// More lines than people say in a minute. Only the newest go to the model.
const LINES: usize = 40;
/// A longer answer than three numbers can have is no answer.
const ANSWER_BYTES: usize = 1_000;

/// One point: the line it opens, and words of this line.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct Point {
    pub line_id: String,
    pub text: String,
}

/// The last minute of a call.
pub struct Missed {
    /// In the order they were said.
    rows: Vec<Row>,
}

impl Missed {
    /// The settled lines that ended in the last minute before `now_ms`, the place in the call where the user asked. Lines
    /// of one microphone for everybody, echoes, and lines whose "not" or "yes" is in doubt are left out.
    pub fn new<'a>(lines: impl IntoIterator<Item = &'a Line>, now_ms: u64) -> Self {
        let from = now_ms.saturating_sub(WINDOW_MS);
        let recent = |line: &&Line| line.start_ms <= now_ms && line.end_ms.unwrap_or(line.start_ms) >= from;
        let mut rows: Vec<Row> = lines.into_iter().filter(recent).filter_map(Row::new).collect();
        rows.sort_by(|a, b| (a.start_ms, &a.line_id).cmp(&(b.start_ms, &b.line_id)));
        rows.drain(..rows.len().saturating_sub(LINES));
        Missed { rows }
    }

    /// What the model gets. `None`: fewer than two lines, or nothing in them that can stand alone. No model is asked then,
    /// and [`Missed::without_model`] has the answer: one line is told when it holds something clear.
    pub fn request(&self) -> Option<Request> {
        self.asks().then(|| Request::new(&self.rows))
    }

    fn asks(&self) -> bool {
        self.rows.len() >= 2 && self.offers().next().is_some()
    }

    /// The points for the model's answer, the oldest first (contract 6.2), and a refusal of the other side that it left out.
    /// [`Missed::without_model`] when nothing in it can
    /// be used, or when there was nothing to ask.
    pub fn points(&self, answer: &str) -> Vec<Point> {
        if !self.asks() {
            return self.without_model();
        }
        let mut chosen: Vec<(usize, usize)> = Vec::new();
        for number in numbers(answer) {
            let Some((row, offer)) = number.checked_sub(1).and_then(|n| self.offers().nth(n)) else { continue };
            // A line opens once.
            if chosen.len() < POINTS && chosen.iter().all(|(other, _)| *other != row) {
                chosen.push((row, offer));
            }
        }
        if chosen.is_empty() {
            return self.without_model();
        }
        self.add_their_refusal(&mut chosen);
        chosen.sort_unstable();
        chosen.into_iter().filter_map(|(row, offer)| self.point(row, offer)).collect()
    }

    /// "We do not agree" of the other side is told, also when the model left it out: nobody may go on with an offer that was
    /// refused. When three are chosen it takes the place of a line of our user: one that says nothing clear, else the oldest
    /// one before it. What our user said after it may be the answer to it. Nothing the other side said goes while a line of ours is there,
    /// because no code can see that "we send you a new one" is a promise; without one of ours, a line that says nothing clear.
    fn add_their_refusal(&self, chosen: &mut Vec<(usize, usize)>) {
        for (at, row) in self.rows.iter().enumerate().rev().filter(|(_, row)| row.who != OUR_USER) {
            let Some(refusal) = row.refusal().filter(|_| chosen.iter().all(|(other, _)| *other != at)) else { continue };
            if chosen.len() >= POINTS {
                let oldest = |goes: &dyn Fn(usize, usize) -> bool| (0..chosen.len()).filter(|n| goes(chosen[*n].0, chosen[*n].1)).min_by_key(|n| chosen[*n].0);
                let is_ours = |row: usize| self.rows[row].who == OUR_USER;
                let is_empty = |row: usize, offer: usize| !self.rows[row].is_clear(offer);
                let ours = oldest(&|row, offer| is_ours(row) && is_empty(row, offer)).or_else(|| oldest(&|row, _| is_ours(row) && row < at));
                let has_ours = chosen.iter().any(|(row, _)| is_ours(*row));
                let Some(goes) = ours.or_else(|| if has_ours { None } else { oldest(&is_empty) }) else { continue };
                chosen.remove(goes);
            }
            chosen.push((at, refusal));
        }
    }

    /// The model is late or down, or was not asked: lines that hold something clear, as they stand, the oldest first. What
    /// the other side said comes before our own lines, a number, price, date or time before a "not" or a cancelling, and the
    /// newest before the others. Empty when there is none: "Nothing new".
    pub fn without_model(&self) -> Vec<Point> {
        let mut chosen: Vec<(bool, Clear, Reverse<usize>, usize)> = Vec::new();
        for (at, row) in self.rows.iter().enumerate() {
            chosen.extend(row.clearest().map(|(clear, offer)| (row.who == OUR_USER, clear, Reverse(at), offer)));
        }
        chosen.sort_unstable();
        chosen.truncate(POINTS);
        chosen.sort_unstable_by_key(|(_, _, Reverse(at), _)| *at);
        chosen.into_iter().filter_map(|(_, _, Reverse(at), offer)| self.point(at, offer)).collect()
    }

    /// Everything that has a number, in the order of the numbers: the row and its place in the row.
    fn offers(&self) -> impl Iterator<Item = (usize, usize)> {
        self.rows.iter().enumerate().flat_map(|(row, r)| (0..r.offers.len()).map(move |offer| (row, offer)))
    }

    fn point(&self, row: usize, offer: usize) -> Option<Point> {
        let row = self.rows.get(row)?;
        Some(Point { line_id: row.line_id.clone(), text: row.offers.get(offer)?.text.clone() })
    }
}

const OUR_USER: char = 'A';

/// "A" is our user, "B" the other side.
fn who(side: Side) -> Option<char> {
    match side {
        Side::Me => Some(OUR_USER),
        Side::Them => Some('B'),
        Side::Both | Side::Unknown => None,
    }
}

/// The numbers of `{"points": [5, 2]}`, also with something around it. Everything else is no answer.
fn numbers(answer: &str) -> Vec<usize> {
    let json = answer.find('{').zip(answer.rfind('}')).and_then(|(from, to)| answer.get(from..=to));
    let Some(json) = json.filter(|json| json.len() <= ANSWER_BYTES) else { return Vec::new() };
    let Ok(answer) = serde_json::from_str::<serde_json::Value>(json) else { return Vec::new() };
    let points = answer.get("points").and_then(|points| points.as_array());
    points.into_iter().flatten().filter_map(|n| usize::try_from(n.as_u64()?).ok()).collect()
}
