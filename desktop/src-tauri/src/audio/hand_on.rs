//! From a Mac's sound block to the recorder: the thread that takes the block's packets to 16 kHz and hands them on, and
//! how one stream takes over from another without a sample lost or heard twice (`platform::macos`, `sound_stops`).

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{RecvTimeoutError, Sender, channel};
use std::thread::JoinHandle;
use std::time::Duration;

use super::dsp::Resampler;
use super::platform::Streams;
use super::types::{AudioChunk, Channel, TARGET_RATE};

/// One block of the device, both sides mono; a side that brought nothing is empty.
pub struct RawPacket {
    pub mic: Vec<f32>,
    pub system: Vec<f32>,
    pub ts_ns: u64,
}

/// What the sound block holds: it only puts packets into a queue without an end.
pub struct Feed(Sender<Option<RawPacket>>);

impl Feed {
    /// After the stream's end nobody takes it any more, and it is dropped here.
    pub fn send(&self, packet: RawPacket) {
        let _ = self.0.send(Some(packet));
    }
}

/// The thread of one stream. Until [`HandOn::records_to`] what the stream takes waits in the queue.
pub struct HandOn {
    /// Without it the thread throws the queue away: another stream recorded meanwhile.
    recorder: Option<Sender<Sender<AudioChunk>>>,
    /// `None` is the end.
    queue: Sender<Option<RawPacket>>,
    finish: Arc<AtomicBool>,
    worker: Option<JoinHandle<()>>,
}

impl HandOn {
    /// `wants`: the sides that are recorded.
    pub fn start(device_rate: u32, wants: Streams) -> std::io::Result<(Self, Feed)> {
        let (queue, packets) = channel::<Option<RawPacket>>();
        let (recorder, waiting) = channel::<Sender<AudioChunk>>();
        let finish = Arc::new(AtomicBool::new(false));
        let finishing = finish.clone();
        let worker = std::thread::Builder::new().name("el-audio-mac".into()).spawn(move || {
            // An error: it never took over, and the running stream has all of this.
            let Ok(tx) = waiting.recv() else { return };
            let mut mic_rs = Resampler::new(device_rate, TARGET_RATE);
            let mut sys_rs = Resampler::new(device_rate, TARGET_RATE);
            loop {
                // The other end lives in the IOProc's block, which Core Audio may hold on to: the flag ends this.
                let packet = match packets.recv_timeout(Duration::from_millis(100)) {
                    Ok(Some(packet)) => packet,
                    Err(RecvTimeoutError::Timeout) if finishing.load(Ordering::SeqCst) => break,
                    Err(RecvTimeoutError::Timeout) => continue,
                    Ok(None) | Err(RecvTimeoutError::Disconnected) => break,
                };
                for (wanted, channel, side, resampler) in [(wants.mic, Channel::Mic, &packet.mic, &mut mic_rs), (wants.system, Channel::System, &packet.system, &mut sys_rs)] {
                    if wanted && !side.is_empty() && tx.send(AudioChunk { channel, samples: resampler.process(side), ts_ns: Some(packet.ts_ns), discontinuity: false }).is_err() {
                        return;
                    }
                }
            }
        })?;
        let feed = Feed(queue.clone());
        Ok((Self { recorder: Some(recorder), queue, finish, worker: Some(worker) }, feed))
    }

    pub fn records_to(&mut self, tx: Sender<AudioChunk>) {
        if let Some(recorder) = self.recorder.take() {
            let _ = recorder.send(tx);
        }
    }

    /// The stream takes nothing more from here on. Everything it took is in the recorder's channel when this returns,
    /// and Core Audio is not asked for anything: closing the device may take as long as it likes afterwards.
    pub fn end_now(&mut self) {
        let _ = self.queue.send(None);
        self.join();
    }

    /// After the device was stopped: what is still on its way from the sound block is waited for too.
    pub fn end(&mut self) {
        self.finish.store(true, Ordering::SeqCst);
        self.join();
    }

    fn join(&mut self) {
        drop(self.recorder.take());
        if let Some(worker) = self.worker.take() {
            let _ = worker.join();
        }
    }

    /// `new` ran beside this one for a while: all this one took is with the recorder before the first packet of `new`, so
    /// the recorder's timeline leaves out what both took.
    pub fn give_over(&mut self, new: &mut HandOn, tx: Sender<AudioChunk>) {
        self.end_now();
        new.records_to(tx);
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::audio::recorder::Recorder;

    const RATE: usize = TARGET_RATE as usize;
    /// 10 ms.
    const BLOCK: usize = RATE / 100;
    const T0: u64 = 5_000_000_000;

    /// Every moment has a loudness of its own for 1.8 s: a sample lost, moved or heard twice shows.
    fn moment(n: usize) -> i16 {
        (n % 28_800) as i16 + 100
    }

    /// The block that begins `n` blocks after the start, as both sides hear it; the other side in the negative.
    fn block(n: usize) -> RawPacket {
        let mic: Vec<f32> = (n * BLOCK..(n + 1) * BLOCK).map(|at| f32::from(moment(at)) / 32_768.0).collect();
        RawPacket { system: mic.iter().map(|sample| -sample).collect(), mic, ts_ns: T0 + n as u64 * 10_000_000 }
    }

    fn wav(path: &std::path::Path) -> Vec<i16> {
        hound::WavReader::open(path).unwrap().samples::<i16>().map(Result::unwrap).collect()
    }

    /// The first stream takes the blocks before `first_ends`, the second one those from `second_begins` to 300, and its first
    /// `silent` ones are zeros, as a new device's are.
    fn recorded(second_begins: usize, silent: usize, first_ends: usize) -> (Vec<i16>, Vec<i16>) {
        let both = Streams { mic: true, system: true };
        let folder = tempfile::tempdir().unwrap();
        let (tx, chunks) = channel();
        let (mut first, first_feed) = HandOn::start(TARGET_RATE, both).unwrap();
        let (mut second, second_feed) = HandOn::start(TARGET_RATE, both).unwrap();
        first.records_to(tx.clone());
        for n in 0..first_ends {
            first_feed.send(block(n));
            if n >= second_begins + silent {
                second_feed.send(block(n));
            } else if n >= second_begins {
                second_feed.send(RawPacket { mic: vec![0.0; BLOCK], system: vec![0.0; BLOCK], ts_ns: block(n).ts_ns });
            }
        }
        first.give_over(&mut second, tx);
        // The first device is not closed yet, and its block still runs.
        for n in first_ends..300 {
            first_feed.send(block(n));
            second_feed.send(block(n));
        }
        second.end();
        let mut recorder = Recorder::create(folder.path(), false).unwrap();
        // Every end of the channel is gone by now, or this would never end.
        for chunk in chunks {
            recorder.push(chunk).unwrap();
        }
        recorder.finish().unwrap();
        (wav(&folder.path().join("mic.wav")), wav(&folder.path().join("system.wav")))
    }

    #[test]
    fn at_a_change_over_every_sample_of_both_sides_is_recorded_once() {
        let whole: Vec<i16> = (0..300 * BLOCK).map(moment).collect();
        // Side by side for 350 ms, for one block, and not at all.
        for (second_begins, silent, first_ends) in [(100, 23, 135), (134, 1, 135), (135, 0, 135)] {
            let (mic, system) = recorded(second_begins, silent, first_ends);
            assert_eq!(mic.len(), whole.len(), "{second_begins} to {first_ends}");
            // One step of the file's 16 bits is allowed.
            let wrong = |side: &[i16], sign: i32| side.iter().zip(&whole).position(|(&is, &was)| (i32::from(is) - sign * i32::from(was)).abs() > 1);
            assert_eq!((wrong(&mic, 1), wrong(&system, -1)), (None, None), "{second_begins} to {first_ends}");
        }
    }

    #[test]
    fn all_of_the_first_stream_comes_before_anything_of_the_second_one() {
        let (tx, chunks) = channel();
        let both = Streams { mic: true, system: true };
        let (mut first, first_feed) = HandOn::start(48_000, both).unwrap();
        let (mut second, second_feed) = HandOn::start(48_000, both).unwrap();
        // The first one is far behind: a busy computer.
        for n in 0..3_000 {
            first_feed.send(block(n));
            if n >= 2_900 {
                second_feed.send(block(n));
            }
        }
        first.records_to(tx.clone());
        first.give_over(&mut second, tx);
        second.end();
        let came: Vec<u64> = chunks.iter().filter(|chunk| chunk.channel == Channel::Mic).map(|chunk| (chunk.ts_ns.unwrap() - T0) / 10_000_000).collect();
        assert!(came.iter().copied().eq((0..3_000).chain(2_900..3_000)), "{} came", came.len());
    }

    #[test]
    fn a_second_stream_that_never_took_over_leaves_nothing_behind() {
        let (tx, chunks) = channel();
        let (mut first, first_feed) = HandOn::start(TARGET_RATE, Streams { mic: true, system: true }).unwrap();
        let (mut second, second_feed) = HandOn::start(TARGET_RATE, Streams { mic: true, system: true }).unwrap();
        first.records_to(tx);
        for n in 0..20 {
            second_feed.send(block(n));
        }
        second.end();
        first_feed.send(block(0));
        first.end();
        assert_eq!(chunks.iter().count(), 2, "the two sides of the one block of the first stream");
    }

    #[test]
    fn only_the_sides_that_are_wanted_are_handed_on() {
        for (wants, sides) in [(Streams { mic: true, system: false }, vec![Channel::Mic]), (Streams { mic: false, system: true }, vec![Channel::System])] {
            let (tx, chunks) = channel();
            let (mut stream, feed) = HandOn::start(TARGET_RATE, wants).unwrap();
            stream.records_to(tx);
            feed.send(block(0));
            stream.end_now();
            feed.send(block(1));
            assert_eq!(chunks.iter().map(|chunk| chunk.channel).collect::<Vec<_>>(), sides, "and nothing after the end");
        }
    }
}
