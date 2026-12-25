//! The second engines that hear a finished line again.
//!
//! What they get is an [`Ask`]: the clip, its language, and the words and facts to compare with. Nothing in it says whose
//! call it is, and only the clip and its language are for an engine outside; the words stay in the relay. No engine is built
//! in yet: [`engines`] is the one place that names them.

use std::pin::Pin;
use std::sync::Arc;

use futures_util::{Stream, stream};
use madad_sound::{Clip, Side};
use serde_json::value::RawValue;

use super::limits::Hold;
use super::lines::{Answer, Word};
use crate::session::SessionDeps;

/// Sound around a line that goes with it: an engine hears a word at the edge better with what is beside it.
pub(super) const BEFORE_MS: u64 = 300;
pub(super) const AFTER_MS: u64 = 300;

/// One finished line to hear again. The sound is gone from memory when this is dropped.
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub struct Ask {
    pub side: Side,
    /// Where the line itself starts and ends: the clip has some of its neighbours on both sides.
    pub start_ms: u64,
    pub end_ms: u64,
    pub lang: Option<String>,
    /// The engine that wrote the words live, when the app says it: one of the same family is no second opinion.
    pub ear1: Option<String>,
    /// The words of the live engine, and each of them with its place.
    pub text: String,
    pub words: Vec<Word>,
    /// The facts in them with their ids, each as the app wrote it (docs/MADAD_CONTRACT.md, "Facts"), at most 32.
    pub facts: Vec<Box<RawValue>>,
    pub clip: Clip,
    /// Counts the bytes of all this for as long as somebody has it.
    #[allow(dead_code, reason = "it gives the bytes back when it is dropped")]
    pub(super) held: Hold,
}

/// What comes back for a line: each answer goes to the app as soon as it is there, a late one of another engine too. It
/// ends without any when nobody has an answer; the app then ends the wait itself.
pub type Listening = Pin<Box<dyn Stream<Item = Answer> + Send>>;

/// Something that hears a line again. It ends by itself, or is dropped: after 6 seconds, or with the call.
pub trait Ears: Send + Sync + std::fmt::Debug {
    fn hear(&self, ask: Ask) -> Listening;
}

/// Hears nothing.
#[derive(Debug)]
struct None_;

impl Ears for None_ {
    fn hear(&self, _: Ask) -> Listening {
        Box::pin(stream::empty())
    }
}

/// The engines of this relay.
pub fn engines(_: &SessionDeps) -> Arc<dyn Ears> {
    Arc::new(None_)
}
