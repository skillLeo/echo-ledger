//! Two-channel recorder: places packets on per-channel timelines anchored at a shared T0, writes
//! `mic.wav` + `system.wav`, forwards live PCM to caption streams and to a call's checks, and on finish pads both
//! channels to equal length and encodes the stereo upload file (Ogg Opus since STO-E).

use std::path::{Path, PathBuf};

use tokio::sync::mpsc::UnboundedSender;
use tokio::sync::mpsc::error::TrySendError;

use super::dsp::{f32_to_i16, rms};
use super::health::HEARD_LEVEL;
use super::live_feed::{LiveFeed, LiveSink};
use super::timeline::{Moments, Timeline, frames_to_nanos};
use super::sleep::{SleepClock, SystemClock};
use super::opus::{encode_mono_opus_from_wav, encode_stereo_opus_from_wavs};
use super::types::{AudioChunk, Channel, TARGET_RATE};
use super::writer::{MonoWav, encode_mono_flac_from_wav, encode_stereo_flac_from_wavs};

/// Sleep shorter than this is not looked for in a gap: the two clocks are read one after the other, and a gap is
/// measured against when packets reached the recorder, not when they were captured.
pub const MIN_SLEEP_NS: u64 = 1_000_000_000;

/// How long after the first packet behind a sleep the packets from before it may still come: what the system and our own
/// threads had not handed over when the computer fell asleep (2 s of room on Windows, and some time to read it).
const ON_THEIR_WAY_NS: u64 = 3_000_000_000;

/// From this much on, a gap that the time awake does not explain is no chance of the delivery: the packet stands behind
/// the sleep.
const BEHIND_FOR_SURE_NS: u64 = 100_000_000;

/// Windows stamps its packets with a clock that runs on while the computer sleeps, a Mac with one that stands still.
const DEVICE_CLOCK_RUNS_IN_SLEEP: bool = cfg!(windows);

/// The other person's voice comes out of the loudspeakers and into the microphone, later than the computer plays it, and
/// the room keeps it for a moment: this long after they were heard (in frames, 0.5 s) the microphone may still hear them.
pub const IN_THE_ROOM: u64 = TARGET_RATE as u64 / 2;

/// The newest sound is usually not older than this (in frames, 0.1 s). When it is, the devices are late.
const NOT_LATE: u64 = TARGET_RATE as u64 / 10;

#[derive(Clone, Debug, serde::Serialize)]
pub struct RecordingOutput {
    pub dir: PathBuf,
    pub mic_wav: PathBuf,
    pub system_wav: PathBuf,
    /// Upload file: stereo Ogg Opus (L = Me, R = Client), or mono for voice-note capture; FLAC before STO-E and when
    /// the Opus encoder fails.
    pub primary: PathBuf,
    pub channels: u16,
    pub duration_ms: u64,
    /// How long each side ([microphone, this computer]) was heard: packets at the far-side warning's level
    /// ([`HEARD_LEVEL`]) or above. Short or silent automatic calls are skipped by it (v1.5, `skipped`).
    pub speech_ms: [u64; 2],
}

/// Sound of one side as it was just written into its file, for the checks of a call (`crate::hearing`). It has no
/// `Debug`: one debug line would put pieces of a call into a log.
pub struct Piece {
    pub channel: Channel,
    /// Where it starts in the side's file, in samples: its place on the recording clock.
    pub start: u64,
    /// The silence the recorder wrote just before it, in samples: a small step of the device's clock, or a gap.
    pub silence: u64,
    /// The device itself said that something is missing before it.
    pub broken: bool,
    pub samples: Vec<i16>,
}

/// Takes the pieces of a side. It has a fixed length: the recorder never waits for it.
pub type CheckSink = tokio::sync::mpsc::Sender<Piece>;

/// A sleep that one side has shown and the other side has not come to yet.
struct SleepToCome {
    /// How much of it has still to go out of this side.
    left_ns: u64,
    /// Until when, on the devices' clock, the side that showed it had sound before it: a packet from before that moment
    /// is from before the sleep for sure.
    not_before_ns: u64,
}

pub struct Recorder {
    dir: PathBuf,
    mic: MonoWav,
    sys: MonoWav,
    mic_tl: Timeline,
    sys_tl: Timeline,
    t0_ns: Option<u64>,
    live: LiveFeed,
    checks: [Option<CheckSink>; 2],
    /// The sides whose voice the person switched off ([`Recorder::set_quiet`]).
    quiet: [bool; 2],
    /// Where each side was switched on again: what stands before it was said while it was off, however late it comes.
    heard_from: [u64; 2],
    /// Where the moment of a press is in the recording.
    moments: Moments,
    /// Until which frame the microphone may hear what the other side said while their voice was off ([`IN_THE_ROOM`]).
    rests_until: u64,
    /// Where each side's last packet ended in its file (what follows is silence until the next one).
    sound_end: [u64; 2],
    levels: [f32; 2],
    /// Frames heard per channel (see [`RecordingOutput::speech_ms`]).
    heard: [u64; 2],
    /// `Some(channel)` = a single-channel recording whose upload file is that channel only (voice notes).
    mono: Option<Channel>,
    /// Tells a sleep from a silence (`push`).
    sleep_clock: Box<dyn SleepClock>,
    /// Time asleep (since boot) already accounted for.
    asleep_seen_ns: u64,
    /// Whether the devices' clock runs on while the computer sleeps. Only then a packet from before a sleep can come behind
    /// it and show nothing of it, and only then the recorder waits for the one that shows it.
    clock_runs_in_sleep: bool,
    /// Time awake when a packet first came behind a sleep that no gap has shown yet.
    behind_sleep_ns: Option<u64>,
    /// Until when, on the devices' clock, the last packet of a side that had a time has sound.
    stamped_until_ns: [Option<u64>; 2],
    /// The sleeps taken out of the file that a side has not come to yet, the oldest first: the other side showed them, and
    /// this side's sound from before them may still be on its way.
    to_come: [Vec<SleepToCome>; 2],
    /// Time awake when each channel's last packet reached the recorder (or the timeline was anchored).
    last_awake_ns: [Option<u64>; 2],
}

impl Recorder {
    /// `mono_system_only` = voice-note capture while playing (only the system channel matters).
    pub fn create(dir: &Path, mono_system_only: bool) -> Result<Self, String> {
        Self::build(dir, mono_system_only.then_some(Channel::System))
    }

    /// Single-channel recording: `Channel::Mic` for a voice note spoken into the microphone,
    /// `Channel::System` for audio playing on this computer.
    pub fn create_mono(dir: &Path, channel: Channel) -> Result<Self, String> {
        Self::build(dir, Some(channel))
    }

    fn build(dir: &Path, mono: Option<Channel>) -> Result<Self, String> {
        std::fs::create_dir_all(dir).map_err(|e| e.to_string())?;
        Ok(Self {
            dir: dir.to_path_buf(),
            mic: MonoWav::create(&dir.join("mic.wav"))?,
            sys: MonoWav::create(&dir.join("system.wav"))?,
            mic_tl: Timeline::new(TARGET_RATE),
            sys_tl: Timeline::new(TARGET_RATE),
            t0_ns: None,
            live: LiveFeed::default(),
            checks: [None, None],
            quiet: [false, false],
            heard_from: [0, 0],
            moments: Moments::default(),
            rests_until: 0,
            sound_end: [0, 0],
            levels: [0.0, 0.0],
            heard: [0, 0],
            mono,
            sleep_clock: Box::new(SystemClock),
            asleep_seen_ns: 0,
            clock_runs_in_sleep: DEVICE_CLOCK_RUNS_IN_SLEEP,
            behind_sleep_ns: None,
            stamped_until_ns: [None; 2],
            to_come: [Vec::new(), Vec::new()],
            last_awake_ns: [None, None],
        })
    }

    /// The clocks it tells a sleep by (tests move them by hand).
    pub fn with_sleep_clock(mut self, clock: Box<dyn SleepClock>) -> Self {
        self.sleep_clock = clock;
        self
    }

    /// Which clock the devices stamp their packets with: one that runs on while the computer sleeps, or one that stands
    /// still (tests say it, the app knows it by its system).
    pub fn with_device_clock(mut self, runs_in_sleep: bool) -> Self {
        self.clock_runs_in_sleep = runs_in_sleep;
        self
    }

    pub fn set_live_sink(&mut self, channel: Channel, sink: Option<UnboundedSender<Vec<u8>>>) {
        self.attach_live(channel, sink.map(LiveSink::from));
    }

    /// The caption stream of a side from now on; told where in the recording it begins.
    pub fn attach_live(&mut self, channel: Channel, sink: Option<LiveSink>) {
        let written = match channel {
            Channel::Mic => self.mic_tl.cursor(),
            Channel::System => self.sys_tl.cursor(),
        };
        let awake_ns = self.sleep_clock.read().awake_ns;
        self.live.runs(awake_ns);
        self.live.attach(channel, sink, written, awake_ns);
    }

    /// Time passed with no packet from either side: the caption streams go on, in silence.
    pub fn look(&mut self) {
        let awake_ns = self.sleep_clock.read().awake_ns;
        self.live.runs(awake_ns);
        self.live.look(awake_ns);
    }

    /// The person switched the voice of a side off, or on again. Whoever gets the sound beside the file gets silence as long
    /// as it was, so every word keeps its time; the file is the same. With the other side off, the microphone rests too while
    /// they are heard, and on until the room has forgotten it, also when their voice is on again by then: through loudspeakers
    /// it hears them, and their words would come back as ours. Whether the call plays in headphones nobody can say for sure (a
    /// call app may have a device of its own), so it rests with them as well.
    pub fn set_quiet(&mut self, channel: Channel, quiet: bool) {
        self.set_quiet_at(channel, quiet, self.sleep_clock.read().awake_ns);
    }

    /// [`Self::set_quiet`], pressed at that moment (time awake). Everything that came before the press has been written, so
    /// the press stands behind it, also when the recorder is behind. When both devices are late, it stands where the time was.
    pub fn set_quiet_at(&mut self, channel: Channel, quiet: bool, pressed_ns: u64) {
        let was_quiet = std::mem::replace(&mut self.quiet[channel.index()], quiet);
        if was_quiet && !quiet {
            let written = self.mic_tl.cursor().max(self.sys_tl.cursor());
            // Never later than now: a time of another clock would keep the side silent to the end.
            let pressed_ns = pressed_ns.min(self.sleep_clock.read().awake_ns);
            let pressed = self.moments.place(pressed_ns, TARGET_RATE).filter(|pressed| *pressed > written + NOT_LATE);
            self.heard_from[channel.index()] = pressed.unwrap_or(written);
        }
    }

    /// How much of the beginning of this side's sound at frame `start` stays here, `long` frames of it. A packet without a
    /// time (`timed`) stands where the side's last sound ended, and says nothing of when it was said.
    fn stays(&self, channel: Channel, start: u64, long: u64, timed: bool) -> usize {
        let all = self.quiet[channel.index()] || channel == Channel::Mic && start < self.rests_until;
        let off = if timed { self.heard_from[channel.index()].saturating_sub(start) } else { 0 };
        if all { long as usize } else { off.min(long) as usize }
    }

    /// Where a side's pieces go for the checks, beside the captions' sink; `None` sends that side nowhere.
    pub fn set_check_sink(&mut self, channel: Channel, sink: Option<CheckSink>) {
        self.checks[channel.index()] = sink;
    }

    pub fn levels(&self) -> [f32; 2] {
        self.levels
    }

    pub fn frames(&self) -> (u64, u64) {
        (self.mic.frames(), self.sys.frames())
    }

    pub fn push(&mut self, chunk: AudioChunk) -> Result<(), String> {
        if chunk.samples.is_empty() {
            return Ok(());
        }
        let now = self.sleep_clock.read();
        self.live.runs(now.awake_ns);
        // The computer slept since this side's last packet: on a device clock that runs through sleep, its packets
        // jump by the time asleep, which is not written as silence. Only the part of the gap the computer was not
        // awake for goes: a side that was quiet (no packets, e.g. the other person silent on Windows' loopback) keeps
        // its silence, however long. A device clock that stops in sleep shows no such gap, and nothing goes.
        let side = chunk.channel.index();
        let asleep = now.asleep_ns.saturating_sub(self.asleep_seen_ns);
        if let (Some(t0), Some(ts), Some(last)) = (self.t0_ns, chunk.ts_ns, self.last_awake_ns[side])
            && (asleep >= MIN_SLEEP_NS || !self.to_come[side].is_empty())
        {
            let cursor = match chunk.channel {
                Channel::Mic => self.mic_tl.cursor(),
                Channel::System => self.sys_tl.cursor(),
            };
            // How far the packet stands behind this side's last sound, by the time this side has come to.
            let own_t0 = t0.saturating_sub(self.to_come[side].iter().map(|sleep| sleep.left_ns).sum::<u64>());
            let sound_end = own_t0 + frames_to_nanos(cursor, TARGET_RATE);
            let mut gap = ts.saturating_sub(sound_end);
            // A sleep that the other side showed first goes out of this side at this side's own gap, and never out of its
            // sound: until that gap comes, its packets were on their way when the computer fell asleep, and they stand
            // where the time from before the sleep puts them. A gap of half the sleep is taken for it, because the
            // clocks of the system and of the devices need not agree to the millisecond; a silence of this side from
            // before the sleep is not, as long as the other side still had sound after it.
            while let Some(sleep) = self.to_come[side].first_mut()
                && ts >= sleep.not_before_ns
                && gap >= sleep.left_ns / 2
            {
                let goes = gap.min(sleep.left_ns);
                gap -= goes;
                sleep.left_ns -= goes;
                if sleep.left_ns > 0 {
                    break;
                }
                self.to_come[side].remove(0);
            }
            if asleep >= MIN_SLEEP_NS {
                let awake = now.awake_ns.saturating_sub(last).saturating_sub(frames_to_nanos(chunk.samples.len() as u64, TARGET_RATE));
                // The computer was awake as long as either side had sound: a pause of this side in sound that came in one
                // go is no sleep while the other side's sound goes on over it. A side whose packets have no time says
                // nothing of it.
                let others_end = self.stamped_until_ns[1 - side].unwrap_or(0);
                let slept = gap.saturating_sub(awake).min(ts.saturating_sub(others_end)).min(asleep);
                if slept >= MIN_SLEEP_NS {
                    self.t0_ns = Some(t0 + slept); // the time of both sides moves on by it, so they stay aligned
                    self.to_come[1 - side].push(SleepToCome { left_ns: slept, not_before_ns: sound_end });
                }
                // Where the devices' clock runs on in a sleep, a packet without the gap may be from before the sleep: the
                // one that shows it comes right after. A clock that stands still shows none, so nothing waits for one.
                let since = now.awake_ns.saturating_sub(*self.behind_sleep_ns.get_or_insert(now.awake_ns));
                if slept >= MIN_SLEEP_NS && self.clock_runs_in_sleep && asleep.saturating_sub(gap) >= MIN_SLEEP_NS {
                    // The gap is too short for all the time asleep: the computer slept again, and what it captured in
                    // between came behind the last sleep. What does not fit into this gap is waited for as before, from
                    // this packet on. A gap that has room for all of it holds all of it, however late the packet came:
                    // nothing of a sleep that one side has passed stays open for the other side to take alone.
                    self.asleep_seen_ns += gap;
                    self.behind_sleep_ns = Some(now.awake_ns);
                } else if slept >= MIN_SLEEP_NS
                    || !self.clock_runs_in_sleep
                    || since >= ON_THEIR_WAY_NS
                    // This packet stands behind the sleep, but it came so much later than the ones before it that less
                    // than a second of its gap is told from that delay. The sleep stays in the file as silence, as it
                    // always did, and it is ticked off, so that the other side keeps it too and both stand together.
                    || (slept >= BEHIND_FOR_SURE_NS && gap >= asleep / 2)
                {
                    self.asleep_seen_ns = now.asleep_ns;
                    self.behind_sleep_ns = None;
                }
            }
        }
        self.last_awake_ns[side] = Some(now.awake_ns);
        if let Some(ts) = chunk.ts_ns {
            self.stamped_until_ns[side] = Some(ts + frames_to_nanos(chunk.samples.len() as u64, TARGET_RATE));
        }
        let (timeline, wav) = match chunk.channel {
            Channel::Mic => (&mut self.mic_tl, &mut self.mic),
            Channel::System => (&mut self.sys_tl, &mut self.sys),
        };
        // T0 comes from the first *timestamped* packet, chosen so that packet lands at its channel's cursor. Packets
        // without a timestamp before it were appended at the cursor; anchoring them at clock zero would place the
        // stamped ones (device time since boot) hours into the file (A6.DR6).
        if self.t0_ns.is_none()
            && let Some(ts) = chunk.ts_ns
        {
            self.t0_ns = Some(ts.saturating_sub(frames_to_nanos(timeline.cursor(), TARGET_RATE)));
            // A side with no packet yet counts its gap from here, and no sleep from before it is waited for.
            self.asleep_seen_ns = now.asleep_ns;
            self.behind_sleep_ns = None;
            self.last_awake_ns = [Some(now.awake_ns); 2];
        }
        let own_t0 = self.t0_ns.unwrap_or(0).saturating_sub(self.to_come[side].iter().map(|sleep| sleep.left_ns).sum::<u64>());
        let placement = timeline.place(own_t0, chunk.ts_ns, chunk.samples.len());
        if placement.pad > 0 {
            wav.write_silence(placement.pad)?;
        }
        let body = &chunk.samples[placement.skip..placement.skip + placement.take];
        let start = wav.frames();
        wav.write(body)?;
        let level = rms(body);
        self.levels[chunk.channel.index()] = level;
        if level >= HEARD_LEVEL {
            self.heard[chunk.channel.index()] += body.len() as u64;
            let said_while_off = self.quiet[Channel::System.index()] || chunk.ts_ns.is_some() && start < self.heard_from[Channel::System.index()];
            if chunk.channel == Channel::System && said_while_off {
                self.rests_until = start + body.len() as u64 + IN_THE_ROOM;
            }
        }

        let at = timeline.cursor() - body.len() as u64;
        if chunk.ts_ns.is_some() && !body.is_empty() {
            self.moments.came(timeline.cursor(), now.awake_ns, TARGET_RATE);
        }

        // From here on it is for others: a voice that is off is silence for every one of them.
        let mut silenced;
        let body = match self.stays(chunk.channel, start, body.len() as u64, chunk.ts_ns.is_some()) {
            0 => body,
            stays => {
                silenced = body.to_vec();
                silenced[..stays].fill(0.0);
                &silenced[..]
            }
        };
        // The caption streams are given every moment of the recording, its quiet ones as they pass (`live_feed`).
        self.live.sound(chunk.channel, at, body);
        self.live.reached(self.mic_tl.cursor().max(self.sys_tl.cursor()), now.awake_ns);
        self.pass_on(chunk.channel, start, chunk.discontinuity, body);
        Ok(())
    }

    /// Hands what was just written to the checks, last of all and without ever waiting: a sink that is full loses this
    /// piece (the next one's place shows it), a sink whose other end is gone is forgotten.
    fn pass_on(&mut self, channel: Channel, start: u64, broken: bool, body: &[f32]) {
        if body.is_empty() {
            return;
        }
        let side = channel.index();
        let silence = start.saturating_sub(std::mem::replace(&mut self.sound_end[side], start + body.len() as u64));
        let Some(sink) = &self.checks[side] else { return };
        // The slot first: a full sink costs no copy.
        let is_gone = match sink.try_reserve() {
            Ok(slot) => {
                slot.send(Piece { channel, start, silence, broken, samples: body.iter().map(|&s| f32_to_i16(s)).collect() });
                false
            }
            Err(error) => error == TrySendError::Closed(()),
        };
        if is_gone {
            self.checks[side] = None;
        }
    }

    /// Pads the shorter channel so both end at the same frame (the common cursor).
    fn even_out(&mut self) -> Result<u64, String> {
        let (mic_frames, sys_frames) = self.frames();
        let total = mic_frames.max(sys_frames);
        self.mic.write_silence((total - mic_frames) as usize)?;
        self.sys.write_silence((total - sys_frames) as usize)?;
        self.mic_tl.advance(total - mic_frames);
        self.sys_tl.advance(total - sys_frames);
        Ok(total)
    }

    /// Marks the point where a pause ended (A3.3): both channels are evened out and the next timestamped packet
    /// re-anchors the timeline so that it lands at the common cursor. The paused span is not written as silence,
    /// so the file holds the recorded time only.
    pub fn mark_resume(&mut self) -> Result<(), String> {
        let total = self.even_out()?;
        self.live.paused(total);
        // What comes now was said after the pause, and it goes on where the files end.
        self.heard_from = self.heard_from.map(|from| from.min(total));
        self.moments = Moments::default();
        self.t0_ns = None;
        self.to_come = [Vec::new(), Vec::new()];
        self.levels = [0.0, 0.0];
        Ok(())
    }

    /// Pads the shorter channel, finalizes both WAVs and encodes the upload file.
    pub fn finish(mut self) -> Result<RecordingOutput, String> {
        let total = self.even_out()?;
        self.mic.finalize()?;
        self.sys.finalize()?;

        let mic_wav = self.dir.join("mic.wav");
        let system_wav = self.dir.join("system.wav");
        // Encoded straight from the WAVs, one block at a time (A6.DR10): flat memory for any length.
        let (primary, channels) = match self.mono {
            Some(channel) => (encode_upload(&self.dir, &[if channel == Channel::Mic { &mic_wav } else { &system_wav }])?, 1),
            None => (encode_upload(&self.dir, &[&mic_wav, &system_wav])?, 2),
        };

        Ok(RecordingOutput {
            dir: self.dir.clone(),
            mic_wav,
            system_wav,
            primary,
            channels,
            duration_ms: total * 1000 / TARGET_RATE as u64,
            speech_ms: self.heard.map(|frames| frames * 1000 / TARGET_RATE as u64),
        })
    }
}

/// The upload file from the channel WAVs (one: a voice note, two: a call, left = the microphone), named as
/// `recording.*` for a call and `voice-note.*` for a voice note. Ogg Opus since STO-E (`recording.ogg`, a third to a
/// quarter of FLAC's size); should the encoder fail, FLAC as before, so a recording is never lost to it.
///
/// A release build stops at once on a panic (`crate::panics`): a recording whose Opus encoding crashed the app would
/// crash it again every time recovery tried it. So `<stem>.opus-trying` is written before encoding and removed once it
/// worked; a folder that still has it goes straight to FLAC.
pub fn encode_upload(dir: &Path, wavs: &[&Path]) -> Result<PathBuf, String> {
    let stem = if wavs.len() == 1 { "voice-note" } else { "recording" };
    if !(1..=2).contains(&wavs.len()) {
        return Err(format!("{} channels: a recording has one or two", wavs.len()));
    }
    let ogg = dir.join(format!("{stem}.ogg"));
    let marker = opus_marker(dir, stem);
    let opus = if marker.exists() {
        Err("an earlier try stopped the app".to_string())
    } else if let Err(e) = std::fs::write(&marker, b"") {
        Err(format!("could not mark the try ({e})"))
    } else {
        match wavs {
            [one] => encode_mono_opus_from_wav(one, &ogg),
            [left, right] => encode_stereo_opus_from_wavs(left, right, &ogg),
            _ => unreachable!("checked above"),
        }
    };
    match opus {
        Ok(()) => {
            let _ = std::fs::remove_file(&marker);
            Ok(ogg)
        }
        Err(e) => {
            // The marker stays: should FLAC crash too, the next try does not start with Opus again.
            eprintln!("[echoledger] Opus encoding failed ({e}); the recording is kept as FLAC");
            let _ = std::fs::remove_file(&ogg);
            let flac = dir.join(format!("{stem}.flac"));
            match wavs {
                [one] => encode_mono_flac_from_wav(one, &flac)?,
                [left, right] => encode_stereo_flac_from_wavs(left, right, &flac)?,
                _ => unreachable!("checked above"),
            }
            Ok(flac)
        }
    }
}

/// `<stem>.opus-trying`: there while the upload file is being encoded as Opus (see [`encode_upload`]).
pub fn opus_marker(dir: &Path, stem: &str) -> PathBuf {
    dir.join(format!("{stem}.opus-trying"))
}
