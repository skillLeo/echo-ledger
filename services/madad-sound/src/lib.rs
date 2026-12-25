//! The sound of a call in memory, written once for the desktop app and the relay, so that one reads exactly what the
//! other writes. The app sends each side in messages of 100 ms ([`frame`]). No file, no log, no network and no clock of
//! its own: every time comes from the caller, in milliseconds on the recording clock.
//!
//! Everything that holds sound is a [`Sound`]: it cannot be printed or serialized, and its bytes are zero once it is
//! dropped. Errors say what is wrong with a message, never what was in it.

#![deny(unsafe_code)]

pub mod frame;
mod sound;

pub use frame::{Broken, Format, Message, Packet, Side};
pub use sound::Sound;

/// Samples a second, one channel.
pub const RATE: u32 = 16_000;
/// The length of one packet in milliseconds.
pub const PACKET_MS: u64 = 20;
/// The samples in one packet.
pub const PACKET_SAMPLES: usize = 320;
