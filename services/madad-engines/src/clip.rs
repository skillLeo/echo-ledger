//! The clip: one speaker, 16 kHz, one channel, 16 bit, in memory only. Nothing here writes sound to a disk.

use std::fmt;
use std::sync::Arc;

use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use thiserror::Error;
use zeroize::Zeroizing;

/// Samples a second of every clip.
pub const SAMPLE_RATE: u32 = 16_000;

const WAV_HEADER: usize = 44;

/// A short piece of one side of a call. Cheap to clone: the samples are shared, and overwritten with zeros when the last
/// one that shares them is dropped. What [`Clip::wav`] and its like give out is the caller's.
#[derive(Clone, PartialEq, Eq)]
pub struct Clip(Arc<Zeroizing<Vec<i16>>>);

impl fmt::Debug for Clip {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Clip({} ms)", self.ms())
    }
}

/// Why a WAV file is not a clip.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Error)]
pub enum WavError {
    #[error("this is not a WAV file")]
    NotWav,
    #[error("the WAV holds compressed or floating-point sound; it must be 16-bit PCM")]
    NotPcm,
    #[error("the WAV is {rate} Hz, {channels} channel(s), {bits} bit; it must be 16000 Hz, 1 channel, 16 bit")]
    Format { rate: u32, channels: u16, bits: u16 },
}

impl Clip {
    /// 16 kHz mono samples. A `Vec` is taken as it is, so no copy of it stays behind.
    pub fn new(samples: impl Into<Vec<i16>>) -> Self {
        Clip(Arc::new(Zeroizing::new(samples.into())))
    }

    /// Reads a WAV file's bytes. A file in another format is refused, never converted.
    pub fn from_wav(bytes: &[u8]) -> Result<Self, WavError> {
        if bytes.get(..4) != Some(b"RIFF") || bytes.get(8..12) != Some(b"WAVE") {
            return Err(WavError::NotWav);
        }
        let mut rest = bytes.get(12..).unwrap_or_default();
        let mut format_ok = false;
        while let (Some(id), Some(size)) = (rest.get(..4), rest.get(4..8)) {
            let size = usize::try_from(u32_at(size, 0)).unwrap_or(usize::MAX);
            let body = rest.get(8..).unwrap_or_default();
            // A recorder that never went back to write the size leaves 0 or the largest number: take what is there.
            let body = if id == b"data" && size == 0 { body } else { body.get(..size).unwrap_or(body) };
            match id {
                b"fmt " => {
                    check_format(body)?;
                    format_ok = true;
                }
                b"data" if format_ok => {
                    return Ok(Clip::new(body.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)).collect::<Vec<_>>()));
                }
                _ => {}
            }
            // Chunks start at even places.
            rest = rest.get(8usize.saturating_add(size).saturating_add(size % 2)..).unwrap_or_default();
        }
        Err(WavError::NotWav)
    }

    pub fn samples(&self) -> &[i16] {
        &self.0
    }

    /// The clip's length, rounded down to a millisecond.
    pub fn ms(&self) -> u64 {
        self.0.len() as u64 * 1000 / u64::from(SAMPLE_RATE)
    }

    /// The samples as bytes, low byte first (`pcm_s16le`), for engines that take raw sound.
    pub fn pcm(&self) -> Vec<u8> {
        self.0.iter().flat_map(|sample| sample.to_le_bytes()).collect()
    }

    /// The clip as a WAV file, made in memory, for engines that want a header.
    pub fn wav(&self) -> Vec<u8> {
        let data = u32::try_from(self.0.len() * 2).unwrap_or(u32::MAX);
        let mut wav = Vec::with_capacity(WAV_HEADER + self.0.len() * 2);
        wav.extend_from_slice(b"RIFF");
        wav.extend_from_slice(&data.saturating_add(36).to_le_bytes());
        wav.extend_from_slice(b"WAVEfmt ");
        wav.extend_from_slice(&16u32.to_le_bytes());
        wav.extend_from_slice(&1u16.to_le_bytes()); // PCM
        wav.extend_from_slice(&1u16.to_le_bytes()); // one channel
        wav.extend_from_slice(&SAMPLE_RATE.to_le_bytes());
        wav.extend_from_slice(&(SAMPLE_RATE * 2).to_le_bytes()); // bytes a second
        wav.extend_from_slice(&2u16.to_le_bytes()); // bytes a sample
        wav.extend_from_slice(&16u16.to_le_bytes()); // bits a sample
        wav.extend_from_slice(b"data");
        wav.extend_from_slice(&data.to_le_bytes());
        wav.extend(self.0.iter().flat_map(|sample| sample.to_le_bytes()));
        wav
    }

    /// [`Clip::wav`] as base64, for vendors that take the sound inside JSON.
    pub fn wav_base64(&self) -> String {
        STANDARD.encode(self.wav())
    }
}

fn u16_at(bytes: &[u8], at: usize) -> u16 {
    bytes.get(at..at + 2).map_or(0, |b| u16::from_le_bytes([b[0], b[1]]))
}

fn u32_at(bytes: &[u8], at: usize) -> u32 {
    bytes.get(at..at + 4).map_or(0, |b| u32::from_le_bytes([b[0], b[1], b[2], b[3]]))
}

fn check_format(fmt: &[u8]) -> Result<(), WavError> {
    // 1 is PCM; 0xFFFE keeps the real format in the first bytes of a longer block.
    let kind = match u16_at(fmt, 0) {
        0xFFFE => u16_at(fmt, 24),
        kind => kind,
    };
    if kind != 1 {
        return Err(WavError::NotPcm);
    }
    let (channels, rate, bits) = (u16_at(fmt, 2), u32_at(fmt, 4), u16_at(fmt, 14));
    if (channels, rate, bits) == (1, SAMPLE_RATE, 16) { Ok(()) } else { Err(WavError::Format { rate, channels, bits }) }
}

#[cfg(test)]
#[allow(clippy::unwrap_used)]
mod tests {
    use super::*;

    #[test]
    fn a_wav_made_here_reads_back_the_same() {
        let clip = Clip::new(vec![0, 1, -1, i16::MAX, i16::MIN]);
        let wav = clip.wav();
        assert_eq!(wav.len(), 44 + 10);
        assert_eq!(&wav[44..], clip.pcm(), "the sound after the header is the raw sound");
        assert_eq!(Clip::from_wav(&wav).unwrap(), clip);
        assert_eq!(STANDARD.decode(clip.wav_base64()).unwrap(), wav);
        assert_eq!(Clip::new(vec![0; 16_000]).ms(), 1000);
        assert_eq!(format!("{:?}", Clip::new(vec![0; 8_000])), "Clip(500 ms)");
    }

    #[test]
    fn the_samples_are_overwritten_when_the_last_copy_goes() {
        /// Does not compile for anything that keeps its content when it is dropped.
        fn overwritten(_: &impl zeroize::ZeroizeOnDrop) {}
        let clip = Clip::new(vec![7; 10]);
        overwritten(&*clip.0);
        let shared = clip.clone();
        drop(clip);
        assert_eq!(shared.samples(), [7; 10], "not before the last one");
    }

    #[test]
    fn other_chunks_odd_sizes_and_unwritten_lengths_are_read() {
        let clip = Clip::new(vec![7; 10]);
        let wav = clip.wav();
        // A LIST chunk of 3 bytes (padded to 4) between the format and the sound.
        let mut listed = wav[..36].to_vec();
        listed.extend_from_slice(b"LIST\x03\0\0\0abc\0");
        listed.extend_from_slice(&wav[36..]);
        assert_eq!(Clip::from_wav(&listed).unwrap(), clip);
        // A recorder that streamed: the data size is the largest number, or 0.
        for size in [u32::MAX, 0] {
            let mut streamed = wav.clone();
            streamed[40..44].copy_from_slice(&size.to_le_bytes());
            assert_eq!(Clip::from_wav(&streamed).unwrap(), clip);
        }
    }

    #[test]
    fn another_format_is_refused_with_what_it_is() {
        let with = |at: usize, bytes: &[u8]| {
            let mut wav = Clip::new(vec![0; 10]).wav();
            wav[at..at + bytes.len()].copy_from_slice(bytes);
            Clip::from_wav(&wav)
        };
        assert_eq!(with(24, &44_100u32.to_le_bytes()), Err(WavError::Format { rate: 44_100, channels: 1, bits: 16 }));
        assert_eq!(with(22, &2u16.to_le_bytes()), Err(WavError::Format { rate: 16_000, channels: 2, bits: 16 }));
        assert_eq!(with(34, &24u16.to_le_bytes()), Err(WavError::Format { rate: 16_000, channels: 1, bits: 24 }));
        assert_eq!(with(20, &3u16.to_le_bytes()), Err(WavError::NotPcm));
        assert!(with(24, &44_100u32.to_le_bytes()).unwrap_err().to_string().contains("44100 Hz"));
    }

    #[test]
    fn broken_files_never_panic() {
        let wav = Clip::new(vec![5; 20]).wav();
        for cut in 0..wav.len() {
            let _ = Clip::from_wav(&wav[..cut]);
        }
        assert_eq!(Clip::from_wav(b""), Err(WavError::NotWav));
        assert_eq!(Clip::from_wav(b"ID3 not a wav at all"), Err(WavError::NotWav));
    }
}
