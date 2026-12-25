//! The day check's facts: days off in nine countries, the next working day for both sides, a clock time in both cities,
//! prayer times, lakh and crore in plain numbers, and which day "Friday" or "next week" means. The tables in `data/` are
//! the truth, each row with its source.
//! What a table does not cover is "not known", never a guess. No network, no clock of its own, no log.

pub mod clock;
pub mod date;
pub mod days;
pub mod money;
pub mod prayer;
pub mod said;
mod said_words;
