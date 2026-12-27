//! One binary message for a piece of sound. [`write`] and [`read`] are the only two places that know its layout, with
//! [`write_piece`] and [`read_piece`] for the sound of an older line.
//!
//! | Bytes | What |
//! |---|---|
//! | 0 | Version, which is also the format of the packets: 1 = Opus, 2 = plain 16-bit samples, little-endian ([`Format`]) |
//! | 1 | Side: 0 = me, 1 = them |
//! | 2 to 9 | Start of the first packet on the recording clock, in milliseconds, big-endian |
//! | 10 to the end | 1 to 5 packets, each with its length first (2 bytes, big-endian) |
//!
//! A packet holds 20 ms, 16 kHz, one channel; five of them are the usual 100 ms, fewer only before a pause or the end.
//! The packets of a message follow each other without a break. The start counts the samples of the recording (16 for
//! each millisecond), it is not read from a wall clock: so the next message starts exactly where this one ends, and any
//! other start means that a piece is missing.
//!
//! A line that is older than what the relay keeps is handed over once more, for one job (services/assist-relay/PROTOCOL.md,
//! "An older line"). Its messages have the same layout and 0x10 more in byte 0: 0x11 = Opus, 0x12 = plain samples. [`read`]
//! refuses them, so nobody can take them for the sound that runs, and [`read_piece`] refuses everything else.

use std::fmt;

use crate::{PACKET_MS, PACKET_SAMPLES, Sound};

/// The packets of a full message: 100 ms.
pub const PACKETS: usize = 5;
/// The largest packet: 20 ms as plain samples. A packed one is never larger than the sound it holds.
pub const MAX_PACKET: usize = PACKET_SAMPLES * 2;
/// The largest message. A longer one can be refused before it is read.
pub const MAX_MESSAGE: usize = HEAD + PACKETS * (LENGTH + MAX_PACKET);
/// The last start a message can have: the largest whole number every language of ours reads the same (2^53 - 1).
pub const MAX_START_MS: u64 = (1 << 53) - 1;

const HEAD: usize = 10;
const LENGTH: usize = 2;
/// So much is on top of the version in a message of an older line.
const PIECE: u8 = 0x10;

/// Whose sound it is. The two sides are never mixed.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Side {
    /// The microphone.
    Me,
    /// The computer's or the phone's own sound: everybody else in the call.
    Them,
}

/// How the packets are packed.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Format {
    /// Opus: about 6 kB a second for each side.
    Opus,
    /// Plain samples: nothing is lost, 32 kB a second for each side. The switch for the day the measurement says that
    /// Opus costs too many words; the relay's limits for each side must grow before it is used in a call.
    Plain,
}

/// Why a message was not written or read. It never holds anything of the message but its first two bytes.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Broken {
    /// Shorter than its own head.
    Short,
    /// A version this build does not know.
    Version(u8),
    /// Neither me nor them.
    Side(u8),
    /// A start past [`MAX_START_MS`].
    Start,
    /// No packet, or more than [`PACKETS`].
    Count,
    /// A length of 0, over [`MAX_PACKET`], or past the end of the message.
    Length,
    /// Not 20 ms of one channel in the format of the message.
    Packet,
}

impl fmt::Display for Broken {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Short => f.write_str("the message is cut off"),
            Self::Version(version) => write!(f, "version {version} is not known"),
            Self::Side(side) => write!(f, "side {side} is not known"),
            Self::Start => f.write_str("the start is out of range"),
            Self::Count => write!(f, "a message holds 1 to {PACKETS} packets"),
            Self::Length => f.write_str("a packet has a wrong length"),
            Self::Packet => f.write_str("a packet is not 20 ms of one channel"),
        }
    }
}

impl std::error::Error for Broken {}

/// 20 ms of one side.
pub struct Packet {
    format: Format,
    sound: Sound,
}

impl Packet {
    /// Refuses bytes that are not 20 ms of one channel: a longer or shorter packet would move everything after it.
    pub fn new(format: Format, bytes: &[u8]) -> Result<Self, Broken> {
        check(format, bytes)?;
        Ok(Self { format, sound: bytes.into() })
    }

    pub fn format(&self) -> Format {
        self.format
    }
}

impl AsRef<[u8]> for Packet {
    fn as_ref(&self) -> &[u8] {
        self.sound.as_ref()
    }
}

/// A message that was read and is whole.
pub struct Message {
    format: Format,
    side: Side,
    start_ms: u64,
    count: u8,
    /// The packets as they travel, each behind its length.
    body: Sound,
}

impl Message {
    pub fn format(&self) -> Format {
        self.format
    }

    pub fn side(&self) -> Side {
        self.side
    }

    /// Where the first packet starts on the recording clock.
    pub fn start_ms(&self) -> u64 {
        self.start_ms
    }

    /// Where the last packet ends: the next message of this side starts here.
    pub fn end_ms(&self) -> u64 {
        self.start_ms + u64::from(self.count) * PACKET_MS
    }

    /// The bytes its packets take.
    pub(crate) fn bytes(&self) -> usize {
        self.body.as_ref().len()
    }

    /// The packets, the oldest first.
    pub fn packets(&self) -> impl Iterator<Item = &[u8]> {
        packets(self.body.as_ref()).map_while(Result::ok)
    }
}

/// One message from 1 to 5 packets of the same format. `start_ms` is where the first one starts.
pub fn write(side: Side, start_ms: u64, packets: &[Packet]) -> Result<Sound, Broken> {
    written(0, side, start_ms, packets)
}

/// The same for the sound of an older line.
pub fn write_piece(side: Side, start_ms: u64, packets: &[Packet]) -> Result<Sound, Broken> {
    written(PIECE, side, start_ms, packets)
}

fn written(kind: u8, side: Side, start_ms: u64, packets: &[Packet]) -> Result<Sound, Broken> {
    let format = packets.first().ok_or(Broken::Count)?.format;
    if packets.len() > PACKETS {
        return Err(Broken::Count);
    }
    if start_ms > MAX_START_MS {
        return Err(Broken::Start);
    }
    if packets.iter().any(|packet| packet.format != format) {
        return Err(Broken::Packet);
    }
    let start = start_ms.to_be_bytes();
    let lengths: Vec<[u8; LENGTH]> = packets.iter().map(|packet| (packet.as_ref().len() as u16).to_be_bytes()).collect();
    let version = match format {
        Format::Opus => 1,
        Format::Plain => 2,
    };
    let side = match side {
        Side::Me => 0,
        Side::Them => 1,
    };
    let head = [kind + version, side];
    let mut parts: Vec<&[u8]> = vec![&head, &start];
    for (length, packet) in lengths.iter().zip(packets) {
        parts.push(length);
        parts.push(packet.as_ref());
    }
    Ok(Sound::join(&parts))
}

/// Reads one message. It is whole and every packet is 20 ms of one channel, or it is refused as a whole.
pub fn read(bytes: &[u8]) -> Result<Message, Broken> {
    read_as(0, bytes)
}

/// Whether a message says that it is sound of an older line. It may be broken all the same.
pub fn is_piece(bytes: &[u8]) -> bool {
    bytes.first().is_some_and(|first| first & 0xf0 == PIECE)
}

/// Reads one message of an older line, as [`read`] reads one of the sound that runs.
pub fn read_piece(bytes: &[u8]) -> Result<Message, Broken> {
    read_as(PIECE, bytes)
}

fn read_as(kind: u8, bytes: &[u8]) -> Result<Message, Broken> {
    let (head, body) = bytes.split_at_checked(HEAD).ok_or(Broken::Short)?;
    let format = match head[0].checked_sub(kind) {
        Some(1) => Format::Opus,
        Some(2) => Format::Plain,
        _ => return Err(Broken::Version(head[0])),
    };
    let side = match head[1] {
        0 => Side::Me,
        1 => Side::Them,
        side => return Err(Broken::Side(side)),
    };
    let start_ms = head[2..].iter().fold(0, |ms, &byte| ms << 8 | u64::from(byte));
    if start_ms > MAX_START_MS {
        return Err(Broken::Start);
    }
    let mut count = 0;
    for packet in packets(body) {
        count += 1;
        if usize::from(count) > PACKETS {
            return Err(Broken::Count);
        }
        check(format, packet?)?;
    }
    if count == 0 {
        return Err(Broken::Count);
    }
    Ok(Message { format, side, start_ms, count, body: body.into() })
}

/// The packets of a body. After a wrong length nothing more can be read, so that error is the last thing it gives.
fn packets(body: &[u8]) -> impl Iterator<Item = Result<&[u8], Broken>> {
    let mut rest = body;
    std::iter::from_fn(move || {
        if rest.is_empty() {
            return None;
        }
        let packet = rest.split_at_checked(LENGTH).and_then(|(length, after)| {
            let length = usize::from(u16::from_be_bytes([length[0], length[1]]));
            if (1..=MAX_PACKET).contains(&length) { after.split_at_checked(length) } else { None }
        });
        rest = packet.map_or(&[], |(_, after)| after);
        Some(packet.map(|(packet, _)| packet).ok_or(Broken::Length))
    })
}

fn check(format: Format, packet: &[u8]) -> Result<(), Broken> {
    if packet.is_empty() || packet.len() > MAX_PACKET {
        return Err(Broken::Length);
    }
    let whole = match format {
        Format::Opus => opus_is_20_ms_mono(packet),
        Format::Plain => packet.len() == MAX_PACKET,
    };
    if whole { Ok(()) } else { Err(Broken::Packet) }
}

/// What the first byte of an Opus packet says (RFC 6716, section 3.1): the length of a frame, one channel or two, and
/// how many frames follow. Lengths are counted in 2.5 ms, so 20 ms are 8.
fn opus_is_20_ms_mono(packet: &[u8]) -> bool {
    let first = packet[0];
    let config = usize::from(first >> 3);
    let frame = match config {
        0..12 => [4, 8, 16, 24][config % 4],
        12..16 => [4, 8][config % 2],
        _ => [1, 2, 4, 8][config % 4],
    };
    let frames = match first & 3 {
        0 => 1,
        1 | 2 => 2,
        _ => packet.get(1).map_or(0, |second| second & 0x3f),
    };
    let stereo = first & 4 != 0;
    !stereo && frame * u32::from(frames) == 8
}
