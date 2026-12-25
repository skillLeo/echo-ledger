//! The sound of a call in memory, written once for the desktop app and the relay, so that one reads exactly what the
//! other writes. No file, no log, no network and no clock of its own: every time comes from the caller, in
//! milliseconds on the recording clock.
//!
//! - [`Encoder`]: 20 ms of samples in, one small [`Packet`] out.
//! - [`frame`]: five packets of one side as one message, 100 ms.
//! - [`Line`]: what an app records of one side, cut into these messages.
//! - [`Ring`]: the last 90 seconds of each side. A missing piece stays a gap.
//! - [`Loudness`]: how loud each packet of a side is, for a caller that waits for a pause.
//! - [`Measured`]: how the last minutes of a side sounded, for an app that says it of a line. Numbers only.
//! - [`Ring::cut`]: a short [`Clip`] for an engine, or the reason why there is none.
//!
//! Everything that holds sound cannot be printed or serialized, and it is zero in memory once it is dropped. Errors say
//! what is wrong and when, never what was in it.

#![deny(unsafe_code, clippy::undocumented_unsafe_blocks)]

mod clip;
pub mod frame;
pub mod line;
mod loudness;
mod measured;
mod opus;
mod ring;
mod sound;

pub use clip::{Clip, Heard, TOO_QUIET};
pub use frame::{Broken, Format, Message, Packet, Side};
pub use line::Line;
pub use loudness::Loudness;
pub use measured::Measured;
pub use opus::{BITS, Encoder, OpusError};
pub use ring::{KEEP_MS, NoClip, NotKept, Ring};
pub use sound::Sound;

/// Samples a second, one channel.
pub const RATE: u32 = 16_000;
/// The samples of one millisecond.
pub const SAMPLES_PER_MS: usize = 16;
/// The length of one packet in milliseconds.
pub const PACKET_MS: u64 = 20;
/// The samples in one packet.
pub const PACKET_SAMPLES: usize = 320;
