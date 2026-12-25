//! Hearing a call: the recording app sends the sound of a running call here, beside its lines, so that a second engine
//! can hear a finished line again. Everything about one call lives inside that call's own object: its sound (`ring`),
//! its lines (`lines`) and, later, the second engines (`ears`). Nothing here writes sound or words to a disk or a log.

pub mod compare;
pub mod ears;
pub mod keys;
pub mod lines;
pub mod pause;
pub mod ring;
pub mod row;
