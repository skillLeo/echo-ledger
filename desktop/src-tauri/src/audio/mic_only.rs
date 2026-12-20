//! The microphone alone, with no recording: dictation's and practice's (V23-08). Its 16-bit PCM goes to one sink (the
//! speech engine's socket) and nowhere else: no recording is created and no audio file is written.

use std::sync::Arc;
use std::sync::atomic::AtomicU32;

use tokio::sync::mpsc::UnboundedSender;

use super::MicStream;
use crate::error::AppResult;

/// Opens the microphone into `sink`; `level` keeps the latest packet's level (0-1, as `f32` bits) for a meter.
pub fn open(sink: UnboundedSender<Vec<u8>>, level: Option<Arc<AtomicU32>>) -> AppResult<MicStream> {
    match level {
        Some(level) => MicStream::start_with_level(sink, level),
        None => MicStream::start(sink),
    }
}
