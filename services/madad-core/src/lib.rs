//! The rules behind the red line, written once for the relay and the desktop app: the key facts reader (prices,
//! percents, numbers, times, dates, codes and every "not", in Arabic, Urdu, Roman Urdu and English), the names of a
//! call, the moment a line settles, the listen-again loop and the calm caption line. No network, no clock, no engine,
//! no logging of words. The shared tables in `data/` are the truth: the same files run against the Python reference and
//! the PHP reader.

pub mod caption_line;
pub mod compare;
pub mod data;
pub mod difflib;
pub mod glued;
pub mod hard_to_hear;
pub mod key_facts;
pub mod listen_again;
pub mod names;
pub mod settle;
pub mod short_answers;
pub mod text;
mod urdu_names;
pub mod value;
