//! Checks 4 and 8: that day is a day off, and words the other side may not know. The rules come later; here stands the way in.

use crate::card::DayOff;
use crate::checks::{Case, Found};
use crate::known::Known;
use crate::line::Seen;

/// What the two checks remember in one call.
#[derive(Default)]
pub(crate) struct Days;

impl Days {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {}

    /// Whether this line needs the first look because of a day in it. Only when that day is off on one side: most lines cost
    /// nothing. The look is given every number and every day of the line, and says for which topic each one is.
    pub fn asks(&self, _known: &Known, _seen: &Seen) -> bool {
        false
    }

    pub fn check(&mut self, _case: &Case) -> Found {
        Found::default()
    }

    /// Our user takes another day of the week on the card. The same card with this day as the better one, or `None` when the day
    /// is off or none of the seven.
    pub fn day(&self, _known: &Known, _card: &DayOff, _date: &str) -> Option<DayOff> {
        None
    }
}
