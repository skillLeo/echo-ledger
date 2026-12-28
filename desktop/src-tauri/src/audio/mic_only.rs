//! The microphone alone, with no recording: dictation's and practice's (V23-08). Its 16-bit PCM goes to one sink (the
//! speech engine's socket) and nowhere else: no recording is created and no audio file is written.

use std::sync::Arc;
use std::sync::atomic::{AtomicU32, Ordering};
use std::sync::mpsc::Receiver;

use tokio::sync::mpsc::UnboundedSender;

use super::types::AudioChunk;
use super::{MicStream, dsp, health};
use crate::error::AppResult;

/// Opens the microphone into `sink`; `level` keeps the latest packet's level (0-1, as `f32` bits) for a meter.
pub fn open(sink: UnboundedSender<Vec<u8>>, level: Option<Arc<AtomicU32>>) -> AppResult<MicStream> {
    match level {
        Some(level) => MicStream::start_with_level(sink, level),
        None => MicStream::start(sink),
    }
}

/// The microphone's thread: each chunk as 16-bit little-endian PCM to `sink`, its level kept in `level`; until the
/// microphone stops or the sink closes. Nothing else: no file, no recording.
pub fn forward(chunks: Receiver<AudioChunk>, sink: UnboundedSender<Vec<u8>>, level: Arc<AtomicU32>) {
    while let Ok(chunk) = chunks.recv() {
        if super::is_end_marker(&chunk) {
            break;
        }
        level.store(health::rms(&chunk.samples).to_bits(), Ordering::Relaxed);
        let mut bytes = Vec::with_capacity(chunk.samples.len() * 2);
        for s in chunk.samples {
            bytes.extend_from_slice(&dsp::f32_to_i16(s).to_le_bytes());
        }
        if sink.send(bytes).is_err() {
            break;
        }
    }
}
