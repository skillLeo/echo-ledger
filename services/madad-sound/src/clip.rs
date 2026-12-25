//! A short piece of one side for an engine.

use zeroize::Zeroize;

use crate::{RATE, SAMPLES_PER_MS, Sound};

/// A line is too quiet when even its loudest 100 ms stay under this level (-40 dBFS; 1.0 is the loudest there is).
/// Speech into a headset is about ten times as loud. A start value.
pub const TOO_QUIET: f32 = 0.01;
/// Samples this close to the end of the scale were cut off by the microphone or the call app.
const FULL: u16 = 32_000;
/// The share of such samples from which on a line counts as clipped: 1 in 1,000. A start value.
const CLIPPED: usize = 1_000;
const LOUDEST_OVER: usize = 100 * SAMPLES_PER_MS;

/// How the line itself sounds, without its margins. A key fact in a line that is not normal always gets a second listen.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Heard {
    Normal,
    TooQuiet,
    Clipped,
}

/// Sound of one side from `from_ms` to `to_ms`: 16 kHz, one channel, nothing filled in, made louder or cleaned.
pub struct Clip {
    samples: Box<[i16]>,
    from_ms: u64,
    heard: Heard,
}

impl Clip {
    /// `line` is where the line itself lies in `samples`.
    pub(crate) fn new(samples: Box<[i16]>, from_ms: u64, line: std::ops::Range<usize>) -> Self {
        let heard = heard(&samples[line]);
        Self { samples, from_ms, heard }
    }

    pub fn samples(&self) -> &[i16] {
        &self.samples
    }

    /// Where the clip starts on the recording clock, the margin before the line included.
    pub fn from_ms(&self) -> u64 {
        self.from_ms
    }

    pub fn to_ms(&self) -> u64 {
        self.from_ms + (self.samples.len() / SAMPLES_PER_MS) as u64
    }

    pub fn heard(&self) -> Heard {
        self.heard
    }

    /// The clip as a WAV file in memory: 16 kHz, 16 bits, one channel.
    pub fn wav(&self) -> Sound {
        const HEAD: usize = 44;
        let data = self.samples.len() * 2;
        Sound::of(HEAD + data, |bytes| {
            let (head, body) = bytes.split_at_mut(HEAD);
            head[..4].copy_from_slice(b"RIFF");
            head[4..8].copy_from_slice(&((HEAD - 8 + data) as u32).to_le_bytes());
            head[8..16].copy_from_slice(b"WAVEfmt ");
            head[16..20].copy_from_slice(&16u32.to_le_bytes());
            head[20..22].copy_from_slice(&1u16.to_le_bytes()); // plain samples
            head[22..24].copy_from_slice(&1u16.to_le_bytes()); // one channel
            head[24..28].copy_from_slice(&RATE.to_le_bytes());
            head[28..32].copy_from_slice(&(RATE * 2).to_le_bytes());
            head[32..34].copy_from_slice(&2u16.to_le_bytes());
            head[34..36].copy_from_slice(&16u16.to_le_bytes());
            head[36..40].copy_from_slice(b"data");
            head[40..].copy_from_slice(&(data as u32).to_le_bytes());
            for (to, sample) in body.chunks_exact_mut(2).zip(&self.samples) {
                to.copy_from_slice(&sample.to_le_bytes());
            }
        })
    }
}

impl Drop for Clip {
    fn drop(&mut self) {
        self.samples.zeroize();
    }
}

fn heard(line: &[i16]) -> Heard {
    let full = line.iter().filter(|sample| sample.unsigned_abs() >= FULL).count();
    if full * CLIPPED > line.len() {
        return Heard::Clipped;
    }
    let level = |part: &[i16]| {
        let sum: f32 = part.iter().map(|&sample| (f32::from(sample) / 32_768.0).powi(2)).sum();
        (sum / part.len() as f32).sqrt()
    };
    if line.chunks(LOUDEST_OVER).all(|part| level(part) < TOO_QUIET) { Heard::TooQuiet } else { Heard::Normal }
}
