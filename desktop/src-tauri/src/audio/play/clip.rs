//! The piece of a recording a proof plays: read from its file, mono, at most a minute, faded at both ends.

use std::fs::File;
use std::io::{BufReader, Read, Seek, SeekFrom};
use std::path::Path;

use crate::audio::dsp::{downmix_to_mono, finite_or_zero, in_rate};
use crate::audio::opus::{decode_ogg_opus_mono_into, is_ogg_opus};
use crate::audio::types::TARGET_RATE;

/// The longest piece played: a proof is a sentence, never a whole call.
pub const MAX_MS: u64 = 60_000;
/// How long the sound takes to come and to go at the ends of a piece, so that it never clicks.
pub const FADE_MS: u64 = 5;

/// Samples a millisecond takes at [`TARGET_RATE`].
const PER_MS: u64 = TARGET_RATE as u64 / 1000;
/// Ends the decoding once the piece is complete: the rest of the recording is not decoded.
const ENOUGH: &str = "the piece is complete";

/// A piece ready to play: mono at [`TARGET_RATE`], never empty, between -1 and 1.
#[derive(Clone, Debug, PartialEq)]
pub struct Clip {
    samples: Vec<f32>,
}

impl Clip {
    /// Samples in memory (mono, [`TARGET_RATE`]) as a piece: cut at [`MAX_MS`], faded at both ends.
    pub fn new(mut samples: Vec<f32>) -> Result<Self, String> {
        samples.truncate((MAX_MS * PER_MS) as usize);
        if samples.is_empty() {
            return Err("there is no sound in this piece".into());
        }
        for sample in &mut samples {
            *sample = finite_or_zero(*sample).clamp(-1.0, 1.0);
        }
        let fade = ((FADE_MS * PER_MS) as usize).min(samples.len() / 2);
        let last = samples.len() - 1;
        for i in 0..fade {
            let gain = i as f32 / fade as f32;
            samples[i] *= gain;
            samples[last - i] *= gain;
        }
        Ok(Self { samples })
    }

    /// The piece from `start_ms` to `end_ms` of a recording's file (Ogg Opus, or a WAV), its sides mixed to mono. One
    /// that runs past the recording's end stops there; one longer than [`MAX_MS`] is cut. An error says nothing of the
    /// file's name or its content.
    pub fn read(path: &Path, start_ms: u64, end_ms: u64) -> Result<Self, String> {
        if end_ms <= start_ms {
            return Err("the piece ends before it starts".into());
        }
        let end_ms = end_ms.min(start_ms.saturating_add(MAX_MS));
        let mut file = File::open(path).map_err(|e| e.to_string())?;
        let mut start = Vec::with_capacity(37);
        (&mut file).take(37).read_to_end(&mut start).map_err(|e| e.to_string())?;
        file.seek(SeekFrom::Start(0)).map_err(|e| e.to_string())?;
        let samples = if is_ogg_opus(&start) {
            from_opus(BufReader::new(file), start_ms, end_ms)?
        } else if start.starts_with(b"RIFF") {
            from_wav(BufReader::new(file), start_ms, end_ms)?
        } else {
            return Err("this audio is neither Ogg Opus nor WAV".into());
        };
        if samples.is_empty() {
            return Err("the recording ends before this piece".into());
        }
        Self::new(samples)
    }

    pub fn samples(&self) -> &[f32] {
        &self.samples
    }

    pub fn duration_ms(&self) -> u64 {
        self.samples.len() as u64 / PER_MS
    }

    /// The piece at a device's rate, never louder than the piece itself.
    pub fn at_rate(&self, rate: u32) -> Vec<f32> {
        let loudest = self.samples.iter().fold(0.0f32, |most, sample| most.max(sample.abs()));
        in_rate(&self.samples, TARGET_RATE, rate).into_iter().map(|sample| sample.clamp(-loudest, loudest)).collect()
    }
}

/// The recording is decoded from its beginning, as Opus needs it, and only the piece is kept.
fn from_opus(reader: impl Read, start_ms: u64, end_ms: u64) -> Result<Vec<f32>, String> {
    let (start, end) = (start_ms.saturating_mul(PER_MS), end_ms.saturating_mul(PER_MS));
    let mut kept: Vec<f32> = Vec::new();
    let mut at = 0u64;
    let decoded = decode_ogg_opus_mono_into(reader, |samples| {
        let from = start.saturating_sub(at).min(samples.len() as u64) as usize;
        let to = end.saturating_sub(at).min(samples.len() as u64) as usize;
        kept.extend(samples[from..to].iter().map(|&s| f32::from(s) / 32_768.0));
        at += samples.len() as u64;
        if at >= end { Err(ENOUGH.into()) } else { Ok(()) }
    });
    match decoded {
        Err(e) if e != ENOUGH => Err(e),
        _ => Ok(kept),
    }
}

fn from_wav(reader: impl Read + Seek, start_ms: u64, end_ms: u64) -> Result<Vec<f32>, String> {
    let mut reader = hound::WavReader::new(reader).map_err(|e| e.to_string())?;
    let spec = reader.spec();
    let frame = |ms: u64| ms.saturating_mul(u64::from(spec.sample_rate)) / 1000;
    let length = u64::from(reader.duration());
    let (start, end) = (frame(start_ms), frame(end_ms).min(length));
    if start >= end {
        return Ok(Vec::new());
    }
    // Inside the file, so within the 32 bits a WAV counts its frames in.
    reader.seek(start as u32).map_err(|e| e.to_string())?;
    let count = (end - start) as usize * usize::from(spec.channels);
    let samples: Result<Vec<f32>, hound::Error> = match spec.sample_format {
        hound::SampleFormat::Float => reader.samples::<f32>().take(count).collect(),
        hound::SampleFormat::Int => {
            let full = (1u64 << (spec.bits_per_sample.clamp(1, 32) - 1)) as f32;
            reader.samples::<i32>().take(count).map(|s| s.map(|s| s as f32 / full)).collect()
        }
    };
    let mono = downmix_to_mono(&samples.map_err(|e| e.to_string())?, usize::from(spec.channels));
    Ok(in_rate(&mono, spec.sample_rate, TARGET_RATE))
}
