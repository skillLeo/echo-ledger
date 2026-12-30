//! Hearing a call: the recording app sends the sound of a running call here, with its lines and a job for each line that
//! a second engine should hear again (PROTOCOL.md, "The sound of a call").
//!
//! Everything of one call lives inside that call's own task ([`call`]): its sound ([`ring`]), its lines ([`lines`]) and the
//! clips that are being heard ([`ears`]). The relay keeps a list of the calls that run ([`calls`]), which knows whose they
//! are and how many bytes they hold together, and has no way to the sound of any. Sound is in memory only, goes after 90
//! seconds and with the call, and neither sound nor words are ever in a log.
//!
//! It shares a process with the live answers, which come first: above a limit a call loses its checks, never an answer.
//!
//! How another part gets a clip (a second engine, for example):
//! 1. It never asks for one. It implements [`ears::Ears`] and is given to the calls in [`ears::engines`]; the call then
//!    asks it, [`ears::Ears::hear`], once for each job `second_ear`, when the sound of the line is there (at most 1 s later).
//! 2. The [`ears::Ask`] says for which side (`side`: me or them), where the line starts and ends, in which language, and has
//!    the words of the live engine (`text`, and `words` with place and confidence) and the `facts` with their ids.
//! 3. `clip` holds that side alone from the line's start to its end, with up to 300 ms before and after; `clip.from_ms()`
//!    and `clip.to_ms()` are places in the recording. `samples()` are 16 kHz mono, `wav()` is the same as a file.
//!    What an engine hears in those 300 ms belongs to the lines beside this one. But a number, a day or a "not" there that is not
//!    of the same person's line before (`before`) is a word of this line that ear 1 lost: it gets a doubt ([`compare`]).
//! 4. It gives back a stream of [`lines::Answer`]s: each goes to the app with the line and its exact words. The first one
//!    gives the line's place free for the next line. After 6 s, or when the call, the ticket, the right or the line ends,
//!    the stream is dropped: keep the `Ask` in it, and copy no sound out.
//!    What a clip costs is asked first of the call's own money ([`money::Money`]): the `Ask` carries it to the row of engines.
//! 5. When the sound is gone already (`too_old`), or is missing (`gap`, `not_yet`, `empty`, `too_long`, `busy`), it is not asked
//!    at all: the app gets the result `{"no_clip": "too_old"}` at once.
//!
//! A fact that two ears heard differently is listened to again ([`again`]), with a longer clip of the same line. When our user
//! asks for it on a line whose sound is gone, the app hands over that one line once more ([`piece`]).
//!
//! What both sides agreed is decided here too, from the lines this relay heard itself ([`agreed`]).
//!
//! A line that the live engine did not translate, or translated wrong, a model translates ([`translate`]).
//!
//! What all of this cost, how fast it was and how often it was right goes to the server as plain counts ([`numbers`]).

pub mod again;
pub mod agreed;
pub mod answers;
mod call;
mod calls;
pub mod compare;
mod early;
pub mod every_line;
pub mod ears;
pub mod keys;
pub mod file;
mod limits;
pub mod lines;
pub mod marks;
pub mod money;
mod must_stop;
mod named;
pub mod numbers;
pub mod pause;
mod piece;
pub mod ring;
pub mod room;
pub mod row;
pub mod ticket;
pub mod translate;
mod viewers;
mod wire;

#[cfg(test)]
pub(crate) use call::FEW_LINES;
pub use calls::{Calls, Refused, Until};
pub use must_stop::MUST_STOP_PATH;
pub use viewers::Viewing;
pub(crate) use viewers::from_of;
pub use wire::{Io, Wire};
pub(crate) use wire::{is_upgrade, upgrade};
