//! When a card stays away although its check is right (docs/MADAD_CHECKS.md, section 8). Which card stands on the screen, one at a
//! time, is the part of the recording app.
//!
//! A person hears of one thing once: of a topic, a promise, a rule, a day or a word. A new value changes the open card. When it
//! is closed, also with "not important", only a value still farther away from the deal is worth another one.

use madad_record::input::Reason;
use madad_record::record::{Side, Worth};

use crate::card::{Finding, What};
use crate::checks::Tap;
use crate::known::Known;
use crate::line::Seen;
use crate::value;

/// Whether a rule keeps a check quiet. Every such rule comes through here under its own name, so that a test can take out one of
/// them and see which dialogue goes wrong.
pub(crate) fn quiet_when(rule: &'static str, holds: bool) -> bool {
    #[cfg(test)]
    if LEFT_OUT.get() == Some(rule) {
        return false;
    }
    #[cfg(test)]
    MET.with_borrow_mut(|met| *met.entry(rule).or_default() |= holds);
    let _ = rule;
    holds
}

#[cfg(test)]
thread_local! {
    /// The one rule that a test has taken out.
    pub(crate) static LEFT_OUT: std::cell::Cell<Option<&'static str>> = const { std::cell::Cell::new(None) };
    /// Every rule that was asked, and whether it held.
    pub(crate) static MET: std::cell::RefCell<std::collections::BTreeMap<&'static str, bool>> = const { std::cell::RefCell::new(std::collections::BTreeMap::new()) };
}

/// The cards of this call, and what our user said to them.
#[derive(Default)]
pub(crate) struct Quiet {
    kept: Vec<Kept>,
}

/// What a card is about. Checks 1 to 3 speak about the same thing when they name the same topics.
#[derive(Clone, PartialEq)]
enum About {
    Topics(Vec<String>),
    Day(String),
    Promise(Side, String),
    Rule(String),
    Words(String),
}

/// The newest card about one thing.
struct Kept {
    about: About,
    id: String,
    check: u8,
    /// Its line, or the later one that answered it, in the order of speech. What was said before that is no news.
    line: (u64, u32),
    /// The value that the first card about it compared with.
    from: Option<Worth>,
    now: Option<Worth>,
    /// The user has seen it.
    is_shown: bool,
    is_open: bool,
    /// How far from `from` the farthest value was that the user has seen.
    farthest: Option<f64>,
    tapped: Option<Tap>,
}

fn order(seen: &Seen) -> (u64, u32) {
    (seen.line.start_ms, seen.line.n)
}

impl About {
    fn new(finding: &Finding) -> Self {
        match &finding.what {
            // "The website and the app" and "the app and the website" are one deal.
            What::Deal { agreed_for, .. } if !agreed_for.is_empty() => {
                let mut topics: Vec<String> = agreed_for.iter().map(|topic| topic.id.clone()).collect();
                topics.sort_unstable();
                About::Topics(topics)
            }
            What::Deal { .. } | What::SameCall { .. } => About::Topics(finding.topic.iter().map(|topic| topic.id.clone()).collect()),
            What::Extra { part, .. } => About::Topics(vec![part.id.clone()]),
            What::DayOff(day, _) => About::Day(day.date.clone()),
            What::Promise { by, what, .. } => About::Promise(*by, what.en.clone()),
            What::YourRule { rule_id, .. } => About::Rule(rule_id.clone()),
            What::OtherWords { said, .. } => About::Words(said.clone()),
        }
    }
}

/// What the value is compared with, and the value.
fn values(finding: &Finding) -> (Option<&Worth>, Option<&Worth>) {
    match &finding.what {
        What::Deal { agreed, now, .. } => (Some(agreed), Some(now)),
        What::SameCall { before, now, .. } => (Some(before), Some(now)),
        What::YourRule { limit, now, .. } => (limit.as_ref(), Some(now)),
        _ => (None, None),
    }
}

fn is_same(a: Option<&Worth>, b: Option<&Worth>) -> bool {
    match (a, b) {
        (Some(a), Some(b)) => a == b || value::same(a, b),
        (a, b) => a.is_none() && b.is_none(),
    }
}

/// Everything for nothing is as far away as it gets.
fn distance(known: &Known, check: u8, from: Option<&Worth>, now: Option<&Worth>) -> Option<f64> {
    if check == 3 { Some(f64::INFINITY) } else { value::distance(known, from?, now?) }
}

impl Quiet {
    /// Another file is open.
    pub fn forget(&mut self) {
        self.kept.clear();
    }

    /// Whether this card may come. `Ok(Some(id))`: it takes the place of the card with this id. `Err`: the rule that keeps it back,
    /// for the counts.
    pub fn speaks(&mut self, known: &Known, seen: &Seen, finding: &Finding) -> Result<Option<String>, &'static str> {
        let about = About::new(finding);
        let Some(kept) = self.kept.iter().find(|kept| kept.about == about) else { return Ok(None) };
        let (from, now) = values(finding);
        let check = finding.what.check();
        let is_same_value = kept.check == check && is_same(kept.now.as_ref(), now);
        // Both sides said yes to another value since: a new story.
        let is_new_deal = check == 1 && kept.check == 1 && !is_same(kept.from.as_ref(), from);
        let is_farther = || match (distance(known, check, kept.from.as_ref().or(from), now), kept.farthest) {
            (Some(distance), Some(farthest)) => distance > farthest,
            _ => false,
        };
        if quiet_when("called_wrong", kept.tapped == Some(Tap::Wrong)) {
            Err("called_wrong")
        } else if quiet_when("said_before_that", order(seen) < kept.line) {
            Err("said_before_that")
        } else if is_new_deal {
            Ok(None)
        } else if is_same_value && quiet_when("shown_already", kept.is_shown) {
            Err("shown_already")
        } else if kept.is_open || !kept.is_shown {
            Ok(Some(kept.id.clone()))
        } else if quiet_when("not_farther_away", !is_farther()) {
            Err("not_farther_away")
        } else {
            Ok(None)
        }
    }

    /// The card was given out under this id.
    pub fn given(&mut self, card_id: &str, seen: &Seen, finding: &Finding) {
        let about = About::new(finding);
        let (from, now) = values(finding);
        let old = self.kept.iter().position(|kept| kept.about == about).map(|at| self.kept.swap_remove(at));
        let is_new_deal = finding.what.check() == 1 && old.as_ref().is_some_and(|old| old.check == 1 && !is_same(old.from.as_ref(), from));
        let old = old.filter(|_| !is_new_deal);
        self.kept.push(Kept {
            about,
            id: card_id.into(),
            check: finding.what.check(),
            line: order(seen),
            now: now.cloned(),
            is_shown: old.as_ref().is_some_and(|old| old.is_shown && old.id == card_id),
            is_open: true,
            farthest: old.as_ref().and_then(|old| old.farthest),
            from: old.and_then(|old| old.from).or(from.cloned()),
            tapped: None,
        });
    }

    /// The user can see it now.
    pub fn shown(&mut self, known: &Known, card_id: &str) {
        if let Some(kept) = self.kept.iter_mut().find(|kept| kept.id == card_id) {
            kept.is_shown = true;
            let distance = distance(known, kept.check, kept.from.as_ref(), kept.now.as_ref());
            kept.farthest = kept.farthest.into_iter().chain(distance).reduce(f64::max);
        }
    }

    pub fn tapped(&mut self, known: &Known, card_id: &str, tap: Tap) {
        // Nobody taps what he cannot see.
        self.shown(known, card_id);
        if let Some(kept) = self.kept.iter_mut().find(|kept| kept.id == card_id) {
            (kept.is_open, kept.tapped) = (false, Some(tap));
        }
    }

    /// The checks took it back. `by`: the line that did it, when it was one.
    pub fn gone(&mut self, card_id: &str, reason: Reason, by: Option<&Seen>) {
        let Some(at) = self.kept.iter().position(|kept| kept.id == card_id) else { return };
        let kept = &mut self.kept[at];
        kept.is_open = false;
        if reason == Reason::Answered {
            kept.line = by.map_or(kept.line, order).max(kept.line);
        } else if kept.is_shown || reason == Reason::LineGone {
            // It stood on something that was never said, so it was no news either. And no card is named after a line that is gone.
            self.kept.swap_remove(at);
        } else {
            kept.line = (0, 0);
        }
    }
}
