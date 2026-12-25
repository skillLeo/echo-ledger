//! Opus, the only file with `unsafe`: `unsafe-libopus` is C translated to Rust, so every call into it is one. The rest of
//! the crate sees [`Encoder`] and `Decoder` only.
//!
//! The library's own `create` and `destroy` are not used: it would free its state with the last sound still in it. The
//! state is one block without pointers into itself, so it lies in a block of ours, which is zero once it is dropped.

#![allow(unsafe_code)]

use std::fmt;

use unsafe_libopus::{
    OPUS_APPLICATION_VOIP, OPUS_OK, OPUS_SET_BITRATE_REQUEST, OPUS_SET_COMPLEXITY_REQUEST, OPUS_SET_SIGNAL_REQUEST,
    OPUS_SET_VBR_REQUEST, OPUS_SIGNAL_VOICE, OpusDecoder, OpusEncoder, opus_decode, opus_decoder_get_size, opus_decoder_init,
    opus_encode, opus_encoder_ctl, opus_encoder_get_size, opus_encoder_init,
};
use zeroize::Zeroize;

use crate::frame::{Format, MAX_PACKET, Packet};
use crate::{PACKET_SAMPLES, RATE};

/// Bits a second for one side. The recording itself keeps 32,000; a short clip gives an engine less to go by.
pub const BITS: i32 = 48_000;
/// The samples by which a decoded packet lags behind what went into the encoder: 6.5 ms. The cutter takes it out again.
pub(crate) const DELAY: usize = 104;

/// The library refused a setting, a frame or a packet. Its number says why.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct OpusError(i32);

impl fmt::Display for OpusError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Opus error {}", self.0)
    }
}

impl std::error::Error for OpusError {}

fn ok(result: i32) -> Result<(), OpusError> {
    if result == OPUS_OK { Ok(()) } else { Err(OpusError(result)) }
}

/// The library's state, which holds the last sound it saw. `u128`, because C's `malloc` gives blocks on 16 bytes too.
struct State(Box<[u128]>);

impl State {
    fn new(bytes: i32) -> Self {
        Self(vec![0; (bytes as usize).div_ceil(size_of::<u128>())].into_boxed_slice())
    }
}

impl Drop for State {
    fn drop(&mut self) {
        self.0.zeroize();
    }
}

/// Packs one side, 20 ms at a time. It remembers what came before, so each side has its own, and after a pause or a
/// lost piece a new one starts.
pub struct Encoder(Option<State>);

impl Encoder {
    /// Opus at [`BITS`], or plain samples.
    pub fn new(format: Format) -> Result<Self, OpusError> {
        match format {
            Format::Opus => Self::opus(BITS),
            Format::Plain => Ok(Self(None)),
        }
    }

    /// Opus at another rate: for measuring how many words each rate costs.
    pub fn opus(bits: i32) -> Result<Self, OpusError> {
        // SAFETY: only works out a size.
        let mut state = State::new(unsafe { opus_encoder_get_size(1) });
        let raw = state.0.as_mut_ptr().cast::<OpusEncoder>();
        // SAFETY: `raw` is a block of ours of the size the library asked for, on 16 bytes, and nobody else has it.
        ok(unsafe { opus_encoder_init(raw, RATE as i32, 1, OPUS_APPLICATION_VOIP) })?;
        for (request, value) in [
            (OPUS_SET_BITRATE_REQUEST, bits),
            (OPUS_SET_VBR_REQUEST, 1),
            (OPUS_SET_SIGNAL_REQUEST, OPUS_SIGNAL_VOICE),
            (OPUS_SET_COMPLEXITY_REQUEST, 10),
        ] {
            // SAFETY: `raw` was set up just above; each of these requests takes one i32.
            ok(unsafe { opus_encoder_ctl!(raw, request, value) })?;
        }
        Ok(Self(Some(state)))
    }

    pub fn encode(&mut self, samples: &[i16; PACKET_SAMPLES]) -> Result<Packet, OpusError> {
        let mut bytes = [0u8; MAX_PACKET];
        let result = match &mut self.0 {
            Some(state) => {
                let raw = state.0.as_mut_ptr().cast::<OpusEncoder>();
                // SAFETY: `raw` was set up in `opus`; it reads PACKET_SAMPLES samples and writes at most `bytes.len()` bytes.
                let len = unsafe { opus_encode(raw, samples.as_ptr(), PACKET_SAMPLES as i32, bytes.as_mut_ptr(), bytes.len() as i32) };
                usize::try_from(len).map_err(|_| OpusError(len)).map(|len| (Format::Opus, len))
            }
            None => {
                for (to, sample) in bytes.chunks_exact_mut(2).zip(samples) {
                    to.copy_from_slice(&sample.to_le_bytes());
                }
                Ok((Format::Plain, bytes.len()))
            }
        };
        let packet = result.and_then(|(format, len)| Packet::new(format, &bytes[..len]).map_err(|_| OpusError(0)));
        bytes.zeroize();
        packet
    }
}

/// Unpacks one side. A new one needs a few packets until it sounds as it should.
pub(crate) struct Decoder(State);

impl Decoder {
    pub(crate) fn new() -> Result<Self, OpusError> {
        // SAFETY: only works out a size.
        let mut state = State::new(unsafe { opus_decoder_get_size(1) });
        let raw = state.0.as_mut_ptr().cast::<OpusDecoder>();
        // SAFETY: `raw` is a block of ours of the size the library asked for, on 16 bytes, and nobody else has it.
        ok(unsafe { opus_decoder_init(raw, RATE as i32, 1) })?;
        Ok(Self(state))
    }

    /// `packet` was checked to hold 20 ms when its message was read.
    pub(crate) fn decode(&mut self, packet: &[u8], samples: &mut [i16; PACKET_SAMPLES]) -> Result<(), OpusError> {
        let raw = self.0.0.as_mut_ptr().cast::<OpusDecoder>();
        // SAFETY: `raw` was set up in `new`; it reads `packet.len()` bytes and writes at most PACKET_SAMPLES samples.
        let count = unsafe { opus_decode(raw, packet.as_ptr(), packet.len() as i32, samples.as_mut_ptr(), PACKET_SAMPLES as i32, 0) };
        if count == PACKET_SAMPLES as i32 { Ok(()) } else { Err(OpusError(count)) }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use unsafe_libopus::OPUS_GET_LOOKAHEAD_REQUEST;

    /// The cutter takes [`DELAY`] out of every clip. Another library version with another delay would move all clips.
    #[test]
    fn the_delay_is_the_one_the_encoder_names() {
        for bits in [24_000, 32_000, BITS, 64_000] {
            let mut encoder = Encoder::opus(bits).unwrap();
            let raw = encoder.0.as_mut().unwrap().0.as_mut_ptr().cast::<OpusEncoder>();
            let mut delay = 0i32;
            // SAFETY: `raw` was set up by `Encoder::opus`, and the request writes one i32.
            assert_eq!(unsafe { opus_encoder_ctl!(raw, OPUS_GET_LOOKAHEAD_REQUEST, &mut delay) }, OPUS_OK);
            assert_eq!(delay as usize, DELAY);
        }
    }

    /// 60,000 packets of invented bytes, each with a right first byte: refused or decoded, never a crash.
    #[test]
    fn any_packet_is_decoded_or_refused() {
        let mut seed = 0x9e37_79b9_7f4a_7c15_u64;
        let mut next = move || {
            seed ^= seed << 13;
            seed ^= seed >> 7;
            seed ^= seed << 17;
            seed
        };
        let mut decoder = Decoder::new().unwrap();
        let (mut decoded, mut refused) = (0, 0);
        let mut samples = [0i16; PACKET_SAMPLES];
        for round in 0..60_000 {
            if round % 50 == 0 {
                decoder = Decoder::new().unwrap();
            }
            let mut bytes: Vec<u8> = (0..1 + next() % 300).map(|_| next() as u8).collect();
            bytes[0] = [1, 5, 9, 13, 15, 19, 23, 27, 31][next() as usize % 9] << 3;
            match decoder.decode(&bytes, &mut samples) {
                Ok(()) => decoded += 1,
                Err(_) => refused += 1,
            }
        }
        println!("{decoded} decoded, {refused} refused");
        assert!(decoded > 10_000);
    }
}
