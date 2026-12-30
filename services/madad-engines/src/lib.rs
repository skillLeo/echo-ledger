//! The engines that hear a caption line a second time. A short clip goes in, `{text, words, confidence, ms}` comes
//! out, the same shape for every vendor; a judge hears the clip with two readings and says which one was spoken.
//!
//! What a vendor's driver has to know is only its request and its answer. Everything else is here once, for all of
//! them: the off switch, the languages, the names list without numbers ([`terms`]), the key in a header ([`key`]), the
//! fixed hosts without redirects ([`http`]), the time limit, the price ([`price`]) and the delete after use
//! ([`copies`]). README.md says how to add a driver.
//!
//! Sound stays in memory. No word, name or key is ever in a log, an error or a `Debug` text.

pub mod again;
mod answer;
pub mod cli;
pub mod clip;
pub mod copies;
pub mod engine;
pub mod engines;
pub mod error;
mod hint_words;
pub mod http;
pub mod info;
pub mod judge;
pub mod judges;
pub mod key;
pub mod language;
pub mod price;
pub mod privacy;
pub mod quota;
pub mod registry;
pub mod terms;
#[cfg(feature = "testing")]
pub mod testing;

pub use clip::Clip;
pub use engine::{Ask, ClipEngine, Heard, Told, Word};
pub use error::{EngineError, SetupError};
pub use info::{Info, Settings};
pub use judge::{Choice, Judge, JudgeAsk, Verdict};
pub use key::Key;
pub use privacy::Sound;
