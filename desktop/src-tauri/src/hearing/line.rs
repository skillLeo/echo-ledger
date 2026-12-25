//! One side of a call, cut into the messages the relay reads: the rules stand in `madad_sound::line`, for the phone too.
//! Here is only how a piece of this app's recorder goes in.

pub use madad_sound::line::{KEEP_PACKETS, Line, Ready};

use crate::audio::recorder;

impl<'a> From<&'a recorder::Piece> for madad_sound::line::Piece<'a> {
    fn from(piece: &'a recorder::Piece) -> Self {
        Self { start: piece.start, silence: piece.silence, broken: piece.broken, samples: &piece.samples }
    }
}
