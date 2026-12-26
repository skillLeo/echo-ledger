//! Deterministic synthetic two-channel source: tones on each channel, a silence gap on the system channel
//! (like endpoint loopback sending no packets), slight clock drift and timestamp jitter.
//! Drives the acceptance test "mocked 2-channel capture → aligned mic.wav + system.wav of equal length".

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::Sender;
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use super::platform::CaptureBackend;
use super::types::{AudioChunk, BackendKind, Channel, TARGET_RATE};

pub struct MockSource {
    /// Packet length in frames (10 ms).
    pub packet: usize,
    pub duration_ms: u64,
    /// System-channel clock drift in parts per million.
    pub drift_ppm: i64,
    /// [start, end) milliseconds during which the system channel sends no packets.
    pub system_gap_ms: (u64, u64),
    pub t0_ns: u64,
}

impl Default for MockSource {
    fn default() -> Self {
        Self { packet: (TARGET_RATE / 100) as usize, duration_ms: 3_000, drift_ppm: 80, system_gap_ms: (1_000, 1_600), t0_ns: 5_000_000_000 }
    }
}

impl MockSource {
    /// All packets for both channels, interleaved in arrival order.
    pub fn chunks(&self) -> Vec<AudioChunk> {
        let mut out = Vec::new();
        let packets = (self.duration_ms * TARGET_RATE as u64 / 1000) / self.packet as u64;
        for p in 0..packets {
            let start_frame = p * self.packet as u64;
            let start_ns = self.t0_ns + start_frame * 1_000_000_000 / TARGET_RATE as u64;
            out.push(AudioChunk { channel: Channel::Mic, samples: tone(start_frame, self.packet, 330.0), ts_ns: Some(start_ns), discontinuity: false });

            let ms = start_frame * 1000 / TARGET_RATE as u64;
            if ms >= self.system_gap_ms.0 && ms < self.system_gap_ms.1 {
                continue; // no packets while "nothing plays"
            }
            let drift = (start_ns - self.t0_ns) as i128 * self.drift_ppm as i128 / 1_000_000;
            let jitter = ((p % 7) as i128 - 3) * 200_000; // ±0.6 ms
            let sys_ns = (start_ns as i128 + drift + jitter) as u64;
            out.push(AudioChunk { channel: Channel::System, samples: tone(start_frame, self.packet, 440.0), ts_ns: Some(sys_ns), discontinuity: false });
        }
        out
    }
}

/// A tone on both channels as it would come from devices, in real time until it is stopped: what the smoke test records
/// (`smoke`). No device is opened.
pub struct LiveTone {
    stop: Arc<AtomicBool>,
    thread: Option<JoinHandle<()>>,
}

impl LiveTone {
    pub fn start(tx: Sender<AudioChunk>) -> std::io::Result<Self> {
        const PACKET: usize = (TARGET_RATE / 100) as usize;
        let stop = Arc::new(AtomicBool::new(false));
        let stopped = stop.clone();
        let thread = std::thread::Builder::new().name("el-tone".into()).spawn(move || {
            let (started, mut packets) = (Instant::now(), 0u64);
            while !stopped.load(Ordering::SeqCst) {
                while Duration::from_millis(packets * 10) <= started.elapsed() {
                    let from = packets * PACKET as u64;
                    for (channel, pitch) in [(Channel::Mic, 330.0), (Channel::System, 440.0)] {
                        let _ = tx.send(AudioChunk { channel, samples: tone(from, PACKET, pitch), ts_ns: Some(5_000_000_000 + packets * 10_000_000), discontinuity: false });
                    }
                    packets += 1;
                }
                std::thread::sleep(Duration::from_millis(5));
            }
        })?;
        Ok(Self { stop, thread: Some(thread) })
    }
}

impl CaptureBackend for LiveTone {
    fn kind(&self) -> BackendKind {
        BackendKind::Mock
    }

    fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        if let Some(thread) = self.thread.take() {
            let _ = thread.join();
        }
    }
}

fn tone(start_frame: u64, len: usize, freq: f32) -> Vec<f32> {
    (0..len)
        .map(|i| {
            let n = (start_frame + i as u64) as f32;
            0.25 * (2.0 * std::f32::consts::PI * freq * n / TARGET_RATE as f32).sin()
        })
        .collect()
}
