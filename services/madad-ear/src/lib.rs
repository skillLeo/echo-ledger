//! The first ear of a call: the messages of a speech engine go in, and what the call's record takes
//! (`madad_record::Input`) comes out: every line with its words' times, how sure the engine was, the languages and the
//! engine's own translation. The computer and the phone use the same, so the same call gives the same record on both.
//!
//! Everything is one way, and each step stands in a file of its own:
//!
//! | Step | File |
//! |---|---|
//! | What Soniox, AssemblyAI and ElevenLabs send, read | [`protocol`] |
//! | A turn that a hand-over from one stream to the next cut in two is one turn | [`seam`] |
//! | A sentence that both microphone and loudspeaker gave is kept once, on the side it was said | [`echo`], [`turns`], [`levels`] |
//! | A long line is cut where a person would stop, never inside a price, a date or a name | [`cut`] |
//! | How a line sounded: good, too quiet, clipped, or with a piece missing | [`line_sound`] |
//! | Which words are which line, the late translation, a line that is taken back | [`heard`] |
//! | They go on in another language than the one we think | [`speaks`] |
//! | All of it for one call | [`FirstEar`] |
//!
//! No clock, no thread, no network, no logging: the app says what time it is and what came. What people said never has a
//! `Debug` that prints it where a log or a panic message could take it by accident ([`protocol::HeardLine`]).
//!
//! The phone feeds [`FirstEar`]. The computer uses the parts on the way of its own captions (`desktop/src-tauri/src/stt`):
//! what has a clock, a timer, a window or a setting stands there.

pub mod cut;
pub mod echo;
pub mod first_ear;
pub mod heard;
pub mod levels;
pub mod line_sound;
pub mod protocol;
pub mod seam;
pub mod speaks;
pub mod turns;

pub use first_ear::{Engine, FirstEar};
pub use turns::{AsCaption, Channel};
