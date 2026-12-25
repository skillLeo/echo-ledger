//! Plays whole calls through the record and says which rule of docs/MADAD_CONTRACT.md it breaks, at which `seq` and for
//! which id. Never the words: they stay in the files.
//!
//! - `saved`: a saved call and a file of inputs, read and written
//! - `unplay`: from a saved call back to what must have gone in
//! - `made_up`: small calls from a seed, with the same three languages and every kind of doubt
//! - `run`: two virtual clocks, `tick` exactly when it is due, late readers on the way
//! - `judge`: the rules, over any stream of messages
//! - `reader`: what a reader of a call knows, also one that comes late
//! - `compare`: what came out against the saved call

// Every test and the example use a part of it.
#![allow(dead_code)]

pub mod compare;
pub mod judge;
pub mod made_up;
pub mod random;
pub mod reader;
pub mod run;
pub mod saved;
pub mod text;
pub mod unplay;
