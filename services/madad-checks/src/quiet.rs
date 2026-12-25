//! When it stays quiet although a check is right (docs/MADAD_CHECKS.md, section 8). The rules come later: until then every card
//! speaks. Which card stands on the screen, and for how long, is the part of the recording app.

use crate::card::Finding;
use crate::checks::Tap;
use crate::known::Known;
use crate::line::Seen;

/// The cards of this call, and what our user said to them.
#[derive(Default)]
pub(crate) struct Quiet;

impl Quiet {
    /// Another file is open.
    pub fn forget(&mut self) {}

    /// Whether this card may come. `Ok(Some(id))`: it takes the place of the card with this id. `Err`: the rule that keeps it back,
    /// for the counts.
    pub fn speaks(&mut self, _known: &Known, _seen: &Seen, _finding: &Finding) -> Result<Option<String>, &'static str> {
        Ok(None)
    }

    /// The card was given out under this id.
    pub fn given(&mut self, _card_id: &str, _finding: &Finding) {}

    /// The user can see it now.
    pub fn shown(&mut self, _card_id: &str) {}

    pub fn tapped(&mut self, _card_id: &str, _tap: Tap) {}
}
