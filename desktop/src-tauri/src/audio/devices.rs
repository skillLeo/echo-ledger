//! Audio devices that change during a recording (Phase 1B): a Bluetooth headset connecting or dropping, a USB headset
//! pulled out, the default device switched in the menu. The recording never ends and never goes silent without saying
//! so: the stream is opened again on the new device (the timeline fills the gap with silence), a line goes to the log,
//! and the pill and the Record page say what happened.
//!
//! The decisions are here, pure and tested with fakes; the platform backends only read the system and open streams.
//! Windows opens one stream per channel and uses [`Reopener`] for each; the Mac opens one aggregate device for both
//! channels and runs [`Supervisor`], which adds watching the device route.

use std::collections::VecDeque;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use serde::Serialize;

use super::missing_sound::{Hole, MissingSound};
use super::sound_stops::{Counted, Mending};
use super::types::Channel;
use crate::call_guard::QuietCount;

/// The first wait before opening again, and the longest one.
pub const FIRST_RETRY: Duration = Duration::from_millis(250);
pub const LONGEST_RETRY: Duration = Duration::from_secs(3);
/// A device still gone after this long is said out loud.
pub const LOST_AFTER: Duration = Duration::from_secs(3);
/// A stream that ran this long was fine: the next failure starts the waits over.
pub const HEALTHY_AFTER: Duration = Duration::from_secs(10);
/// A running stream that delivers nothing for this long has stalled (a device died without telling anyone).
pub const STALL_AFTER: Duration = Duration::from_secs(4);
/// A new stream's first packet may take longer: macOS's own permission prompt can hold it back, and a device can be slow
/// to wake.
pub const FIRST_PACKET_WITHIN: Duration = Duration::from_secs(10);
/// The same for the first stream that opens anew after a stop of the system's sound: there was no prompt, and its device was
/// awake. One that it is too short for gets [`FIRST_PACKET_WITHIN`] the next time.
pub const FIRST_PACKET_AFTER_A_STOP: Duration = Duration::from_secs(2);
/// So many openings after such a stop go the quick way; the next one is like any other.
const QUICK_OPENINGS: u8 = 2;
/// How long "Microphone changed to …" stays.
pub const MOVED_NOTE_FOR: Duration = Duration::from_secs(8);
/// What the pill says for a few seconds when a recording of their voice moves to the device the call app plays on
/// (Windows 10, `sound_route`): the device's friendly name in its place, isolated in a right-to-left language
/// (`words::tr_with`).
pub const FOLLOWED_LINE: &str = "Now using :device for their voice";
/// How long it stays.
pub const FOLLOWED_NOTE_FOR: Duration = Duration::from_secs(3);
/// A recording counts as getting no sound after this long without a single packet of audio (since its start, its last
/// resume or its last packet): a device that opens and delivers nothing records nothing, and is said at once.
pub const NO_SOUND_AFTER: Duration = Duration::from_secs(5);
/// What is said then of a recording with the microphone in it.
pub const NO_SOUND_MIC: &str = "No sound is coming in. Check the microphone.";
/// What is said then of a voice note of this computer's sound (no microphone in it).
pub const NO_SOUND_COMPUTER: &str = "No sound is coming in from this computer.";
/// What is said of a recording whose microphone alone gives not one packet for [`MIC_SILENT_AFTER`]: the other side is recorded, the
/// person is not. A quiet or muted microphone sends packets of silence and is never meant.
pub const MIC_SILENT: &str = "Your microphone gives no sound: your voice is not recorded. Choose your real microphone in Settings.";
/// Its few words.
pub const MIC_SILENT_SHORT: &str = "Check mic";
pub const MIC_SILENT_AFTER: Duration = NO_SOUND_AFTER;
/// What is said while both devices are lost, the microphone, or this computer's sound.
pub const NO_DEVICES: &str = "No sound devices: nothing is recorded until one returns.";
pub const NO_MICROPHONE: &str = "No microphone: recording the other side only.";
pub const NO_COMPUTER_SOUND: &str = "No computer sound: recording your voice only.";
/// The few words the closed pill has room for (its name's place); the whole line on hover and for screen readers.
pub const NO_SOUND_SHORT: &str = "No sound coming in";

/// Words in a device's name that mean a headset or earbuds (the sound goes to the ears, not the room). Never "beats"
/// alone: Beats makes speakers too (the Beats Pill); its headphones by their lines' names.
const HEADSET_NAMES: [&str; 13] =
    ["headset", "headphone", "earphone", "earbud", "airpods", "buds", "hands-free", "powerbeats", "beats fit", "beats solo", "beats studio", "beats flex", "beatsx"];

/// Words in a device's name that mean a speaker, whatever its connection (a Bluetooth speaker is no headset).
const SPEAKER_NAMES: [&str; 11] = ["speaker", "pill", "soundlink", "homepod", "soundbar", "sonos", "megaboom", "wonderboom", "jbl flip", "jbl charge", "jbl go"];

/// Whether headphones are in use (pure, V23-25): what the system says the output device is (Windows its form factor, a
/// Mac its transport and data source), else its name: one that says headset or headphones, or a Bluetooth device whose
/// name says no speaker. Then the microphone hears only the person, not the other side through speakers.
pub fn headphones_in_use(output: Option<&crate::audio::platform::OutputDevice>) -> bool {
    use crate::audio::platform::OutputForm;
    let Some(o) = output else { return false };
    match o.form {
        OutputForm::Headphones => true,
        OutputForm::Speakers => false,
        OutputForm::Unknown => {
            let name = o.name.to_lowercase();
            !SPEAKER_NAMES.iter().any(|w| name.contains(w)) && (o.bluetooth || HEADSET_NAMES.iter().any(|w| name.contains(w)))
        }
    }
}

/// [`headphones_in_use`] for the output now (the device listing can take a moment: called off the async runtime).
pub fn headphones_now() -> bool {
    headphones_in_use(crate::audio::platform::output_device().as_ref())
}

/// The line for a recording that has had no audio at all for `silent_ms` (pure): none before [`NO_SOUND_AFTER`].
pub fn no_sound_line(silent_ms: u64, mic: bool) -> Option<&'static str> {
    (silent_ms >= NO_SOUND_AFTER.as_millis() as u64).then_some(if mic { NO_SOUND_MIC } else { NO_SOUND_COMPUTER })
}

/// Something the person should know about the devices of the running recording.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case", tag = "kind")]
pub enum DeviceNotice {
    /// The channel now records from another device.
    Moved { channel: Channel, name: Option<String> },
    /// The channel has had no device for a while; the recording goes on without it.
    Lost { channel: Channel },
    /// A lost channel has a device again.
    Back { channel: Channel, name: Option<String> },
    /// Their voice is recorded from the device the call app plays on now (Windows 10, `sound_route`), moved there while
    /// the recording ran. Its kind is for the log only.
    Followed {
        name: Option<String>,
        #[serde(skip)]
        device_kind: super::sound_route::DeviceKind,
    },
}

impl DeviceNotice {
    /// The line for the log: which side and what happened, never the device's name.
    pub fn log_line(&self) -> String {
        match self {
            DeviceNotice::Moved { channel, .. } => format!("{channel:?} capture moved to another device; the recording goes on"),
            DeviceNotice::Lost { channel } => format!("{channel:?} capture has no device; the recording goes on without it"),
            DeviceNotice::Back { channel, .. } => format!("{channel:?} capture has a device again"),
            DeviceNotice::Followed { device_kind, .. } => format!("System capture moved to the device the call app plays on ({device_kind}); the recording goes on"),
        }
    }
}

/// How long an open stream may deliver nothing before it counts as stalled: `delivered` is whether it ever did.
pub fn packet_limit(delivered: bool) -> Duration {
    if delivered { STALL_AFTER } else { FIRST_PACKET_WITHIN }
}

/// What the capture threads have to say until the core next asks (once a second while recording).
#[derive(Clone, Debug, Default)]
pub struct DeviceLog(Arc<Mutex<VecDeque<DeviceNotice>>>);

impl DeviceLog {
    pub fn push(&self, notice: DeviceNotice) {
        eprintln!("[echoledger] {}", notice.log_line());
        let mut queue = self.0.lock().unwrap_or_else(|p| p.into_inner());
        if queue.len() < 64 {
            queue.push_back(notice);
        }
    }

    pub fn take(&self) -> Vec<DeviceNotice> {
        self.0.lock().unwrap_or_else(|p| p.into_inner()).drain(..).collect()
    }
}

/// One channel's way back to a device: how long to wait, when to say it is gone, what to say when it returns.
#[derive(Clone, Debug)]
pub struct Reopener {
    channel: Channel,
    wait: Duration,
    /// When the channel last lost its stream, until it has one again.
    down_since: Option<Instant>,
    said_lost: bool,
    open_since: Option<Instant>,
    opened_before: bool,
    failures: u32,
    /// The device the last stream opened on, for a channel that says (`opened_on`).
    device: Option<String>,
    /// Since when streams have opened and delivered nothing, until one does.
    stalled_since: Option<Instant>,
    said_stalled: bool,
}

impl Reopener {
    pub fn new(channel: Channel) -> Self {
        Self { channel, wait: FIRST_RETRY, down_since: None, said_lost: false, open_since: None, opened_before: false, failures: 0, device: None, stalled_since: None, said_stalled: false }
    }

    /// The stream is open on device `id` (none for a stream with no device of its own). Opened again on the same device
    /// is no news, only a passing error or a stall: nothing changed for the person.
    pub fn opened_on(&mut self, now: Instant, id: Option<String>, name: Option<String>) -> Option<DeviceNotice> {
        let moved = self.device != id;
        self.device = id;
        self.opened(now, name).filter(|notice| moved || matches!(notice, DeviceNotice::Back { .. }))
    }

    /// The stream is open again on the device the call app plays on (Windows 10, `sound_route`), moved there from a
    /// running stream: its own news, never "changed" or "back". None when it is the device it was on already.
    pub fn followed_to(&mut self, now: Instant, id: Option<String>, name: Option<String>, device_kind: super::sound_route::DeviceKind) -> Option<DeviceNotice> {
        let moved = self.device != id;
        self.device = id;
        let _ = self.opened(now, None);
        moved.then_some(DeviceNotice::Followed { name, device_kind })
    }

    /// An open stream delivered nothing for its whole limit. Once may be a hiccup; streams that keep delivering nothing
    /// are the same as no device, even though each one opens: said once, until audio arrives.
    pub fn stalled(&mut self, now: Instant) -> Option<DeviceNotice> {
        let since = *self.stalled_since.get_or_insert(now);
        (!self.said_stalled && now.saturating_duration_since(since) >= STALL_AFTER).then(|| {
            self.said_stalled = true;
            DeviceNotice::Lost { channel: self.channel }
        })
    }

    /// Audio is arriving: a stall is over, and said to be if it was said to have begun.
    pub fn delivering(&mut self) -> Option<DeviceNotice> {
        self.stalled_since = None;
        std::mem::take(&mut self.said_stalled).then_some(DeviceNotice::Back { channel: self.channel, name: None })
    }

    /// The stream is open. The first open says nothing; later ones say where the channel went.
    pub fn opened(&mut self, now: Instant, name: Option<String>) -> Option<DeviceNotice> {
        let reopened = self.opened_before;
        let said_lost = self.said_lost;
        self.opened_before = true;
        self.open_since = Some(now);
        self.down_since = None;
        self.said_lost = false;
        self.failures = 0;
        if said_lost {
            Some(DeviceNotice::Back { channel: self.channel, name })
        } else if reopened {
            Some(DeviceNotice::Moved { channel: self.channel, name })
        } else {
            None
        }
    }

    /// The stream ended or could not be opened: how long to wait, and the notice when the device has been gone long
    /// enough to say so (once per loss).
    pub fn failed(&mut self, now: Instant) -> (Duration, Option<DeviceNotice>) {
        if self.open_since.take().is_some_and(|since| now.saturating_duration_since(since) >= HEALTHY_AFTER) {
            self.wait = FIRST_RETRY;
        }
        self.failures = self.failures.saturating_add(1);
        let since = *self.down_since.get_or_insert(now);
        let notice = (!self.said_lost && now.saturating_duration_since(since) >= LOST_AFTER).then(|| {
            self.said_lost = true;
            DeviceNotice::Lost { channel: self.channel }
        });
        let wait = self.wait;
        self.wait = (self.wait * 2).min(LONGEST_RETRY);
        (wait, notice)
    }

    /// Whether the channel ever had a stream in this recording.
    pub fn ever_opened(&self) -> bool {
        self.opened_before
    }

    /// Failures in a row since the last open.
    pub fn failures(&self) -> u32 {
        self.failures
    }

    pub fn is_lost(&self) -> bool {
        self.said_lost
    }
}

/// Windows: whether a failed process-loopback stream gives way to endpoint loopback (all system sound). At once when it
/// never opened (the feature does not work on this computer), after three failures in a row when it did.
pub fn fall_back_to_endpoint(ever_opened: bool, failures: u32) -> bool {
    if ever_opened { failures >= 3 } else { failures >= 1 }
}

/// The devices a recording should be on (their ids, never shown): `None` when the system has none.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Route {
    pub mic: Option<String>,
    pub output: Option<String>,
}

/// Why a running stream must be opened again.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Change {
    Mic,
    Output,
    /// The microphone is put together from others, and one of them came or went.
    Parts,
    /// The device's sample rate moved under the stream (a Bluetooth headset switching profile), so its audio would
    /// come out at the wrong speed.
    Rate,
    Stalled,
}

impl Change {
    fn says(self) -> &'static str {
        match self {
            Change::Mic => "the microphone changed",
            Change::Output => "the sound output changed",
            Change::Parts => "a part of the microphone came or went",
            Change::Rate => "the sample rate changed",
            Change::Stalled => "no audio arrived",
        }
    }
}

/// What the Mac's supervisor needs from the system.
pub trait CaptureHost {
    type Stream;
    /// The devices a recording should be on now.
    fn want(&self) -> Route;
    fn open(&mut self, route: &Route) -> Result<Self::Stream, String>;
    fn close(&mut self, stream: Self::Stream);
    /// Packets the stream delivered so far.
    fn packets(&self, stream: &Self::Stream) -> u64;
    /// The device's sample rate is no longer the one the stream opened with.
    fn rate_moved(&self, stream: &Self::Stream) -> bool;
    /// The stream's microphone is put together from others, and they are not those any more that it opened with.
    fn parts_moved(&self, _stream: &Self::Stream) -> bool {
        false
    }
    /// Looks whether the stream's microphone can give sound at all, before it is asked for the devices: one that cannot is not wanted
    /// again. Never waits.
    fn look_at_mic(&mut self, _stream: &Self::Stream) {}
    /// A device's name for the person (only ever shown on this computer).
    fn device_name(&self, id: &str) -> Option<String>;
    /// What the stream counted, where a stop of the system's sound can break its other side (`sound_stops`); else none.
    fn counted(&self, _stream: &Self::Stream) -> Option<Counted> {
        None
    }
    /// The same as [`CaptureHost::open`], after such a stop.
    fn open_quickly(&mut self, route: &Route) -> Result<Self::Stream, String> {
        self.open(route)
    }
    /// Has the listener with this number open beside the recording, and no other one; none: no listener. What it counted, once
    /// it answers. Never waits for it.
    fn beside(&mut self, _route: &Route, _number: Option<u64>) -> Option<Counted> {
        None
    }
    /// The person asks for the other side once more; false while it is on its way already.
    fn tries_again(&mut self) -> bool {
        true
    }
    /// Whether a stream that was not there in time has come (`in_time`): it is handed over by the next [`CaptureHost::open`]. Asked in
    /// every look, and never waits.
    fn has_come(&mut self) -> bool {
        false
    }
    /// The time after an opening of the look at `looked`: it may have taken long.
    fn opened_at(&self, looked: Instant) -> Instant {
        looked
    }
}

/// Watches one open stream and its route, and keeps a stream open on the right devices while a recording runs. Call
/// [`Supervisor::look`] ten times a second.
pub struct Supervisor<S> {
    stream: Option<S>,
    route: Route,
    /// The microphone and the system channel share the one stream: both are told what happens to it.
    wants_mic: bool,
    wants_system: bool,
    mic: Reopener,
    system: Reopener,
    next_try: Option<Instant>,
    last_packets: u64,
    last_packet_at: Instant,
    /// Streams open but deliver nothing: since when, and whether the person was told.
    stalled_since: Option<Instant>,
    said_stalled: bool,
    mending: Mending,
    missing: MissingSound,
    /// Quick openings that are left, and whether the open stream is one that has brought nothing yet.
    quick: u8,
    opened_quickly: bool,
    looks: u8,
}

impl<S> Supervisor<S> {
    /// `stream` is the first stream, already open on `route`.
    pub fn new(stream: S, route: Route, wants_mic: bool, wants_system: bool, now: Instant) -> Self {
        let (mut mic, mut system) = (Reopener::new(Channel::Mic), Reopener::new(Channel::System));
        mic.opened(now, None);
        system.opened(now, None);
        Self { stream: Some(stream), route, wants_mic, wants_system, mic, system, next_try: None, last_packets: 0, last_packet_at: now, stalled_since: None, said_stalled: false, mending: Mending::default(), missing: MissingSound::default(), quick: 0, opened_quickly: false, looks: 0 }
    }

    pub fn is_open(&self) -> bool {
        self.stream.is_some()
    }

    /// The stream, to close it when the recording stops.
    pub fn take_stream(&mut self) -> Option<S> {
        self.missing.ends();
        self.stream.take()
    }

    /// Where the other side was missing although it was there (`missing_sound`), since this was last asked.
    pub fn take_missing(&mut self) -> Vec<Hole> {
        self.missing.take()
    }

    /// Closes the open stream so the next tick opens it again on the same devices (System Audio Recording was allowed
    /// during the recording): not a failure, and no news about the devices.
    pub fn restart<H: CaptureHost<Stream = S>>(&mut self, host: &mut H, now: Instant) {
        if let Some(stream) = self.stream.take() {
            host.close(stream);
        }
        self.next_try = Some(now);
    }

    /// One look, ten times a second: at the sound each time, at the devices once a second.
    pub fn look<H: CaptureHost<Stream = S>>(&mut self, host: &mut H, now: Instant) -> Vec<DeviceNotice> {
        if host.has_come() {
            // The stream of now closes first, and the sound of what comes began before that: no moment of the microphone is lost.
            self.restart(host, now);
            return self.tick(host, now);
        }
        let mut notices = self.mend(host, now);
        self.looks = (self.looks + 1) % 10;
        if self.looks == 0 {
            notices.extend(self.tick(host, now));
        }
        notices
    }

    /// After the system's sound stood still, the stream closes and opens at once on the same devices when its other side is
    /// broken (`sound_stops`), with the way of [`Supervisor::restart`].
    fn mend<H: CaptureHost<Stream = S>>(&mut self, host: &mut H, now: Instant) -> Vec<DeviceNotice> {
        // A recording of the microphone alone has no other side to lose.
        let counted = self.stream.as_ref().filter(|_| self.wants_system).and_then(|stream| host.counted(stream));
        // Asked in every look: a listener lives only beside an open stream whose other side can break.
        let beside = host.beside(&self.route, counted.and(self.mending.listener()));
        let Some(counted) = counted else {
            // The microphone waits too: not for the next full second.
            return if self.stream.is_none() && self.quick > 0 { self.tick(host, now) } else { Vec::new() };
        };
        if let Some(line) = self.mending.log_line(counted) {
            eprintln!("[echoledger] capture: {line}");
        }
        self.missing.look(counted, beside);
        let Some(broken) = self.mending.look(counted, beside, now) else { return Vec::new() };
        self.missing.opens_anew();
        self.mending.opens_anew(broken, counted);
        // A headset whose rate moved with the stop is like a device that has just changed.
        let moved = self.stream.as_ref().is_some_and(|stream| host.rate_moved(stream));
        self.quick = if moved { 0 } else { QUICK_OPENINGS };
        self.restart(host, now);
        self.tick(host, now)
    }

    /// Why the open stream must go, if it must.
    fn change<H: CaptureHost<Stream = S>>(&self, host: &H, want: &Route, now: Instant) -> Option<Change> {
        let stream = self.stream.as_ref()?;
        if self.wants_mic && want.mic != self.route.mic {
            return Some(Change::Mic);
        }
        if want.output != self.route.output {
            return Some(Change::Output);
        }
        if self.wants_mic && host.parts_moved(stream) {
            return Some(Change::Parts);
        }
        if host.rate_moved(stream) {
            return Some(Change::Rate);
        }
        let limit = if self.opened_quickly && self.quick > 0 { FIRST_PACKET_AFTER_A_STOP } else { packet_limit(self.last_packets != 0) };
        (now.saturating_duration_since(self.last_packet_at) >= limit).then_some(Change::Stalled)
    }

    /// The channels this recording records.
    fn channels(&self) -> Vec<Channel> {
        let mut channels = Vec::new();
        if self.wants_mic {
            channels.push(Channel::Mic);
        }
        if self.wants_system {
            channels.push(Channel::System);
        }
        channels
    }

    /// One look at the devices, about once a second. Moves the stream when the devices changed, keeps trying while it cannot open, and
    /// returns what the person should be told.
    pub fn tick<H: CaptureHost<Stream = S>>(&mut self, host: &mut H, now: Instant) -> Vec<DeviceNotice> {
        let mut notices = Vec::new();
        if let Some(stream) = self.stream.as_ref().filter(|_| self.wants_mic) {
            host.look_at_mic(stream);
        }
        let want = host.want();
        if let Some(stream) = &self.stream {
            let packets = host.packets(stream);
            if packets != self.last_packets {
                self.last_packets = packets;
                self.last_packet_at = now;
                self.stalled_since = None;
                (self.quick, self.opened_quickly) = (0, false);
                if std::mem::take(&mut self.said_stalled) {
                    notices.extend(self.channels().into_iter().map(|channel| DeviceNotice::Back { channel, name: None }));
                }
            }
        }
        // A microphone that is simply absent stays lost while the other side records on.
        if self.stream.is_some() && self.wants_mic && self.route.mic.is_none() {
            notices.extend(self.mic.failed(now).1);
        }
        if let Some(change) = self.change(host, &want, now) {
            eprintln!("[echoledger] capture: {}; opening the stream again", change.says());
            if change == Change::Stalled {
                // A stream that keeps delivering nothing is the same as no device: said once, until audio arrives.
                let since = *self.stalled_since.get_or_insert(now);
                if !self.said_stalled && now.saturating_duration_since(since) >= STALL_AFTER {
                    self.said_stalled = true;
                    notices.extend(self.channels().into_iter().map(|channel| DeviceNotice::Lost { channel }));
                }
            }
            if let Some(stream) = self.stream.take() {
                host.close(stream);
            }
            self.next_try = Some(now);
            // A move to a new device is not a failure: it says Moved when it opens.
            let _ = self.mic.failed(now);
            let _ = self.system.failed(now);
        }
        if self.stream.is_some() {
            return notices;
        }
        if self.next_try.is_some_and(|at| now < at) {
            return notices;
        }
        let (mic_was, output_was) = (self.route.mic.clone(), self.route.output.clone());
        // A device that has just changed gets all the time it needs, also when it has to open once more.
        let quickly = self.quick > 0 && want == self.route;
        self.quick = if quickly { self.quick - 1 } else { 0 };
        match if quickly { host.open_quickly(&want) } else { host.open(&want) } {
            Ok(stream) => {
                self.stream = Some(stream);
                self.opened_quickly = quickly;
                // Its own time begins now, however long the opening took.
                let opened = host.opened_at(now);
                self.mending.new_stream(quickly, opened);
                self.missing.new_stream();
                self.last_packets = 0;
                self.last_packet_at = opened;
                self.next_try = None;
                // A microphone that is simply absent leaves the system channel recording: the microphone is lost.
                if self.wants_mic {
                    match &want.mic {
                        Some(id) => {
                            let name = host.device_name(id);
                            let notice = self.mic.opened(now, name);
                            // Only a microphone that really changed is news; a stream reopened for the speakers is not.
                            let moved = mic_was.as_deref() != Some(id.as_str());
                            notices.extend(notice.filter(|n| moved || matches!(n, DeviceNotice::Back { .. })));
                        }
                        None => {
                            let (_, notice) = self.mic.failed(now);
                            notices.extend(notice);
                        }
                    }
                }
                if self.wants_system {
                    let name = want.output.as_deref().and_then(|id| host.device_name(id));
                    let notice = self.system.opened(now, name);
                    let moved = output_was != want.output;
                    notices.extend(notice.filter(|n| moved || matches!(n, DeviceNotice::Back { .. })));
                }
                self.route = want;
            }
            Err(error) => {
                eprintln!("[echoledger] capture could not open: {error}");
                let (wait, notice) = if self.wants_system { self.system.failed(now) } else { self.mic.failed(now) };
                notices.extend(notice);
                if self.wants_system && self.wants_mic {
                    let (_, notice) = self.mic.failed(now);
                    notices.extend(notice);
                }
                self.next_try = Some(now + wait);
            }
        }
        notices
    }
}

/// The thread of a recording's devices: looks ten times a second until `stop`, then closes what is open. `again`: the person asks for
/// the other side once more (System Audio Recording allowed meanwhile).
pub fn watch<H: CaptureHost>(mut host: H, mut supervisor: Supervisor<H::Stream>, stop: &AtomicBool, again: &AtomicBool, log: &DeviceLog, mut tells: impl FnMut(Vec<Hole>), close: fn(H::Stream)) {
    while !stop.load(Ordering::SeqCst) {
        if again.swap(false, Ordering::SeqCst) && host.tries_again() {
            supervisor.restart(&mut host, Instant::now());
        }
        for notice in supervisor.look(&mut host, Instant::now()) {
            log.push(notice);
        }
        tells(supervisor.take_missing());
        std::thread::sleep(Duration::from_millis(100));
    }
    let stream = supervisor.take_stream();
    // Before it closes: a device that hangs there is left behind, and the last hole would go with it.
    tells(supervisor.take_missing());
    if let Some(stream) = stream {
        close(stream);
    }
}

/// One line about the recording's devices, for the pill and the Record page.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct DeviceNote {
    pub text: String,
    /// The same in the few words the closed pill has room for, when the line is longer than that.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub short: Option<String>,
    /// Something is missing from the recording right now (not just news).
    pub warning: bool,
    /// Which device a warning is about: `mic` (the microphone, or no sound from it) or `sound` (this computer's sound,
    /// both devices, or no sound from this computer); none for news. The pill's short status says it with its icon.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub device: Option<&'static str>,
    /// News that their voice now comes from the device the call app plays on ([`FOLLOWED_LINE`]): the pill says it
    /// under itself in either look, with its sound icon.
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub followed: bool,
    /// The device's name as `text` says it (the follow's news): when the line is longer than its row, the pill cuts the
    /// name, never the sentence round it.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub name: Option<String>,
}

/// Which device a warning line is about (pure): the microphone's three lines are `mic`; every other is `sound`.
pub fn device_of(line: &str) -> &'static str {
    if [NO_MICROPHONE, NO_SOUND_MIC, MIC_SILENT].contains(&line) { "mic" } else { "sound" }
}

impl DeviceNote {
    /// A warning: the line in the window's language, its few words when it has them, and the device it is about.
    fn warned(line: &'static str, short: Option<&'static str>) -> Self {
        DeviceNote { text: crate::words::tr(line), short: short.map(crate::words::tr), warning: true, device: Some(device_of(line)), followed: false, name: None }
    }
}

/// What the person is told about the running recording's devices: a lost channel until it returns, news for a few
/// seconds.
#[derive(Clone, Debug, Default)]
pub struct DeviceStatus {
    lost: [bool; 2],
    /// The line, when it was said, how long it stays, and the device's name when it is [`FOLLOWED_LINE`].
    news: Option<News>,
    /// No audio at all is coming in ([`no_sound_line`]): said before anything else, until sound comes in.
    no_sound: Option<(&'static str, bool)>,
    /// The microphone alone gives nothing ([`MIC_SILENT`]), and since when it had its last new chance.
    mic_silent: bool,
    mic_quiet: QuietCount,
}

impl DeviceStatus {
    /// The recording ticker's look at the audio coming in, once a second.
    /// `line` with whether the recording takes both sides (a call): there a lost device is the truer line.
    pub fn set_no_sound(&mut self, line: Option<(&'static str, bool)>) {
        self.no_sound = line;
    }

    /// The same look at the microphone alone: how long it has given nothing, if somebody can tell
    /// ([`super::CaptureController::mic_silent_for`]). It is counted anew from another microphone and from the computer's wake.
    pub fn look_at_mic(&mut self, silent_ms: Option<u64>, now: Instant) {
        self.mic_silent = self.mic_quiet.tick(now, silent_ms, true).is_some_and(|ms| ms >= MIC_SILENT_AFTER.as_millis() as u64);
    }

    /// The recording's microphone is lost (no device to record from).
    pub fn mic_lost(&self) -> bool {
        self.lost[Channel::Mic.index()]
    }

    pub fn apply(&mut self, notice: &DeviceNotice, now: Instant) {
        if matches!(notice, DeviceNotice::Moved { channel: Channel::Mic, .. } | DeviceNotice::Back { channel: Channel::Mic, .. }) {
            self.mic_quiet.restart(now);
            self.mic_silent = false;
        }
        match notice {
            DeviceNotice::Moved { channel, name } => self.tell(*channel, News::moved(*channel, name.as_deref(), now)),
            DeviceNotice::Lost { channel } => {
                self.lost[channel.index()] = true;
                self.news = None;
            }
            DeviceNotice::Back { channel, name } => {
                self.lost[channel.index()] = false;
                self.tell(*channel, News::moved(*channel, name.as_deref(), now));
            }
            // A device with no name to say is only logged.
            DeviceNotice::Followed { name, .. } => {
                if let Some(news) = News::followed(name.as_deref(), now) {
                    self.tell(Channel::System, news);
                }
            }
        }
    }

    /// One line of news. A headset that takes over both sides at once is told by its microphone, which is what the
    /// person is speaking into.
    fn tell(&mut self, channel: Channel, news: News) {
        let same_moment = self.news.as_ref().is_some_and(|said| said.at == news.at);
        if channel == Channel::Mic || !same_moment {
            self.news = Some(news);
        }
    }

    pub fn note(&self, now: Instant) -> Option<DeviceNote> {
        // Fresh news before "no sound": a Bluetooth headset's switch is a few seconds of nothing, and "Microphone changed
        // to AirPods" says why.
        let news = self
            .news
            .as_ref()
            .filter(|news| now.saturating_duration_since(news.at) < news.lasts)
            .map(|news| DeviceNote { text: news.text.clone(), short: None, warning: false, device: None, followed: news.name.is_some(), name: news.name.clone() });
        let (mic, system) = (self.lost[Channel::Mic.index()], self.lost[Channel::System.index()]);
        let warning = match (mic, system) {
            (true, true) => Some(NO_DEVICES),
            (true, false) => Some(NO_MICROPHONE),
            (false, true) => Some(NO_COMPUTER_SOUND),
            (false, false) => None,
        };
        // Before any news: it begins some seconds after the news of another microphone, and the person's own voice is missing.
        if self.mic_silent && !mic {
            return Some(DeviceNote::warned(MIC_SILENT, Some(MIC_SILENT_SHORT)));
        }
        // "No sound" only where it is the truer line: a note of one source; in a call, or with both lost, what is lost is.
        if let Some((text, both_sides)) = self.no_sound
            && (warning.is_none() || !(both_sides || (mic && system)))
        {
            return news.or_else(|| Some(DeviceNote::warned(text, Some(NO_SOUND_SHORT))));
        }
        warning.map(|text| DeviceNote::warned(text, None)).or(news)
    }
}

/// One line of news about the devices, for as long as it stays.
#[derive(Clone, Debug)]
struct News {
    text: String,
    at: Instant,
    lasts: Duration,
    /// [`FOLLOWED_LINE`]'s device, as the line names it; none for any other news.
    name: Option<String>,
}

impl News {
    fn moved(channel: Channel, name: Option<&str>, at: Instant) -> Self {
        News { text: moved_sentence(channel, name), at, lasts: MOVED_NOTE_FOR, name: None }
    }

    /// [`FOLLOWED_LINE`] in the window's language, for its 3 s; none without a name to put in it.
    fn followed(name: Option<&str>, at: Instant) -> Option<Self> {
        let name = name.map(str::trim).filter(|n| !n.is_empty())?;
        Some(News { text: crate::words::tr_with(FOLLOWED_LINE, &[("device", name)]), at, lasts: FOLLOWED_NOTE_FOR, name: Some(name.to_string()) })
    }
}

fn moved_sentence(channel: Channel, name: Option<&str>) -> String {
    match (channel, name.map(str::trim).filter(|n| !n.is_empty())) {
        (Channel::Mic, Some(name)) => format!("Microphone changed to {name}. Still recording."),
        (Channel::Mic, None) => "Microphone changed. Still recording.".to_string(),
        (Channel::System, Some(name)) => format!("Sound output changed to {name}. Still recording."),
        (Channel::System, None) => "Sound output changed. Still recording.".to_string(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn headphones_come_from_the_device_s_type_and_from_its_name_only_when_the_system_says_nothing() {
        use crate::audio::platform::{OutputDevice, OutputForm, form_of_endpoint, form_of_mac_output};
        let out = |name: &str, bluetooth: bool, form: OutputForm| OutputDevice { name: name.into(), bluetooth, form };
        // Windows: the endpoint's form factor. Headphones (3), a headset (5), a handset (6) are worn; speakers (1), line
        // out (2), S/PDIF (8) and a display (9) play to the room; anything else says nothing.
        assert_eq!([3, 5, 6].map(|f| form_of_endpoint(Some(f))), [OutputForm::Headphones; 3]);
        assert_eq!([1, 2, 8, 9].map(|f| form_of_endpoint(Some(f))), [OutputForm::Speakers; 4]);
        assert_eq!([Some(0), Some(7), Some(10), None].map(form_of_endpoint), [OutputForm::Unknown; 4]);
        // Mac: the built-in output by its data source (the jack's headphones or the speakers); a display, HDMI or AirPlay
        // plays to the room; Bluetooth, USB and the rest say nothing of their type.
        let (built_in, hdmi, airplay, bluetooth, usb) = (0x626c_746e, 0x6864_6d69, 0x6169_7270, 0x626c_7565, 0x7573_6220);
        assert_eq!(form_of_mac_output(Some(built_in), Some(u32::from_be_bytes(*b"hdpn"))), OutputForm::Headphones);
        assert_eq!(form_of_mac_output(Some(built_in), Some(u32::from_be_bytes(*b"ispk"))), OutputForm::Speakers);
        assert_eq!(form_of_mac_output(Some(built_in), None), OutputForm::Unknown);
        assert_eq!([hdmi, airplay].map(|t| form_of_mac_output(Some(t), None)), [OutputForm::Speakers; 2]);
        assert_eq!([Some(bluetooth), Some(usb), None].map(|t| form_of_mac_output(t, None)), [OutputForm::Unknown; 3]);
        // The type wins over the name, both ways.
        assert!(!headphones_in_use(Some(&out("Beats Pill+", true, OutputForm::Speakers))));
        assert!(headphones_in_use(Some(&out("Speakers (USB Audio)", false, OutputForm::Headphones))));
        // The name only when the type says nothing: "beats" alone never means headphones (the Beats Pill is a speaker).
        assert!(!headphones_in_use(Some(&out("Beats Pill", true, OutputForm::Unknown))));
        assert!(!headphones_in_use(Some(&out("Beats Pill", false, OutputForm::Unknown))));
        assert!(headphones_in_use(Some(&out("Powerbeats Pro", true, OutputForm::Unknown))));
        assert!(headphones_in_use(Some(&out("Beats Studio Buds", false, OutputForm::Unknown))));
        assert!(headphones_in_use(Some(&out("WH-1000XM4", true, OutputForm::Unknown))), "Bluetooth, nothing named");
        assert!(!headphones_in_use(Some(&out("JBL Flip 6", true, OutputForm::Unknown))));
        assert!(!headphones_in_use(Some(&out("Living Room HomePod", false, OutputForm::Unknown))));
        assert!(headphones_in_use(Some(&out("External Headphones", false, OutputForm::Unknown))));
        assert!(!headphones_in_use(Some(&out("MacBook Pro Speakers", false, OutputForm::Unknown))));
    }

    /// A Mac recorded 0 bytes for 40 s (the device opened and never delivered) and the pill said only "No microphone:
    /// recording the other side only." after about 20 s, on a note that records nothing else.
    #[test]
    fn a_recording_that_gets_no_sound_for_5_s_says_so_until_sound_comes_in() {
        assert_eq!(NO_SOUND_AFTER, Duration::from_secs(5));
        assert_eq!(no_sound_line(4_999, true), None, "a device may take a moment to start");
        assert_eq!(no_sound_line(5_000, true), Some(NO_SOUND_MIC));
        assert_eq!(no_sound_line(5_000, false), Some(NO_SOUND_COMPUTER), "a voice note of this computer's sound");
        let now = Instant::now();
        // A note of one source (a mic note): its one device is lost, so "no sound" says what to do.
        let mut status = DeviceStatus::default();
        status.apply(&DeviceNotice::Lost { channel: Channel::Mic }, now);
        status.set_no_sound(Some((NO_SOUND_MIC, false)));
        let note = status.note(now).expect("said");
        assert_eq!(note, DeviceNote { text: "No sound is coming in. Check the microphone.".into(), short: Some("No sound coming in".into()), warning: true, device: Some("mic"), followed: false, name: None });
        // Sound came in: the line goes, and what is still lost is said again.
        status.set_no_sound(None);
        assert_eq!(status.note(now), Some(DeviceNote { text: "No microphone: recording the other side only.".into(), short: None, warning: true, device: Some("mic"), followed: false, name: None }));
        // A call (both sides): a lost device is the true line (the other side may simply be quiet).
        let mut call = DeviceStatus::default();
        call.apply(&DeviceNotice::Lost { channel: Channel::Mic }, now);
        call.set_no_sound(Some((NO_SOUND_MIC, true)));
        assert_eq!(call.note(now).unwrap().text, "No microphone: recording the other side only.");
        // Both lost: nothing is recorded, whatever the recording.
        for both_sides in [true, false] {
            let mut none = DeviceStatus::default();
            none.apply(&DeviceNotice::Lost { channel: Channel::Mic }, now);
            none.apply(&DeviceNotice::Lost { channel: Channel::System }, now);
            none.set_no_sound(Some((NO_SOUND_MIC, both_sides)));
            assert_eq!(none.note(now).unwrap().text, "No sound devices: nothing is recorded until one returns.", "{both_sides}");
        }
        // A call with nothing lost: no sound at all is said.
        let mut quiet = DeviceStatus::default();
        quiet.set_no_sound(Some((NO_SOUND_MIC, true)));
        assert_eq!(quiet.note(now).unwrap().short.as_deref(), Some("No sound coming in"));
        let mut computer = DeviceStatus::default();
        computer.set_no_sound(Some((NO_SOUND_COMPUTER, false)));
        assert_eq!(computer.note(now).unwrap().text, "No sound is coming in from this computer.");
    }

    /// The ticker's looks, once a second from `from` to `to` (seconds), at a microphone that gave its last packet at `last`. The seconds
    /// at which the line stood.
    fn silent_looks(status: &mut DeviceStatus, t0: Instant, seconds: std::ops::RangeInclusive<u64>, last: u64) -> Vec<u64> {
        seconds
            .filter(|&second| {
                status.look_at_mic(Some((second - last) * 1_000), at(t0, second));
                status.note(at(t0, second)).is_some_and(|note| note.text == MIC_SILENT)
            })
            .collect()
    }

    #[test]
    fn a_microphone_that_gives_nothing_is_said_within_ten_seconds_until_sound_comes() {
        let t0 = Instant::now();
        let mut status = DeviceStatus::default();
        assert_eq!(silent_looks(&mut status, t0, 1..=20, 0), (5..=20).collect::<Vec<u64>>(), "from 5 s on, one line that stays");
        let note = status.note(at(t0, 20)).unwrap();
        assert_eq!(note, DeviceNote { text: "Your microphone gives no sound: your voice is not recorded. Choose your real microphone in Settings.".into(), short: Some("Check mic".into()), warning: true, device: Some("mic"), followed: false, name: None });
        // Sound comes: it goes by itself. It stops again: again within ten seconds of the last packet.
        status.look_at_mic(Some(20), at(t0, 21));
        assert_eq!(status.note(at(t0, 21)), None);
        assert_eq!(silent_looks(&mut status, t0, 22..=30, 21), (26..=30).collect::<Vec<u64>>());
        // Paused, or nobody can tell: no line.
        status.look_at_mic(None, at(t0, 31));
        assert_eq!(status.note(at(t0, 31)), None);
        // A quiet or a muted person sends silence: the last packet is never old.
        let mut quiet = DeviceStatus::default();
        assert_eq!((1..=3 * 60 * 60).filter(|&second| { quiet.look_at_mic(Some(10), at(t0, second)); quiet.note(at(t0, second)).is_some() }).count(), 0, "three hours");
    }

    #[test]
    fn another_microphone_in_the_middle_begins_the_ten_seconds_anew_and_the_line_comes_once() {
        let t0 = Instant::now();
        let mut status = DeviceStatus::default();
        assert_eq!(silent_looks(&mut status, t0, 1..=9, 0).first(), Some(&5));
        // Another one, which gives nothing either: its news, and then the line, which no news holds back.
        status.apply(&DeviceNotice::Moved { channel: Channel::Mic, name: Some("USB mic".into()) }, at(t0, 10));
        assert_eq!(status.note(at(t0, 10)).unwrap().text, "Microphone changed to USB mic. Still recording.");
        let stood = silent_looks(&mut status, t0, 11..=30, 0);
        assert_eq!(stood, (15..=30).collect::<Vec<u64>>(), "gone at the change, back once, and it stays");
        // The speakers change meanwhile: no new chance for the microphone, and the voice is missing still.
        status.apply(&DeviceNotice::Moved { channel: Channel::System, name: Some("TV".into()) }, at(t0, 31));
        assert_eq!(silent_looks(&mut status, t0, 31..=35, 0), (31..=35).collect::<Vec<u64>>());
        // One that works: only its news.
        status.apply(&DeviceNotice::Moved { channel: Channel::Mic, name: Some("Built-in".into()) }, at(t0, 36));
        for second in 36..=60 {
            status.look_at_mic(Some(10), at(t0, second));
            assert_eq!(status.note(at(t0, second)).map(|note| note.warning), (second < 44).then_some(false), "{second}");
        }
    }

    #[test]
    fn a_lost_microphone_and_a_computer_that_slept_get_no_second_and_no_wrong_line() {
        let t0 = Instant::now();
        // Lost: its own line, however long it gives nothing. Back: it has its ten seconds.
        let mut lost = DeviceStatus::default();
        lost.apply(&DeviceNotice::Lost { channel: Channel::Mic }, at(t0, 3));
        assert!(silent_looks(&mut lost, t0, 4..=30, 0).is_empty());
        assert_eq!(lost.note(at(t0, 30)).unwrap().text, NO_MICROPHONE);
        lost.apply(&DeviceNotice::Back { channel: Channel::Mic, name: None }, at(t0, 31));
        assert_eq!(silent_looks(&mut lost, t0, 31..=37, 0), [36, 37]);
        // Slept for an hour: Windows' clock went on, and the first look comes before the first packet.
        let mut slept = DeviceStatus::default();
        assert!(silent_looks(&mut slept, t0, 1..=2, 0).is_empty());
        assert_eq!(silent_looks(&mut slept, t0, 3_602..=3_608, 2), [3_607, 3_608], "counted from the wake");
        // Windows sends nothing of the other side while nobody speaks there: the line does not become another one.
        let mut call = DeviceStatus::default();
        silent_looks(&mut call, t0, 1..=10, 0);
        call.set_no_sound(Some((NO_SOUND_MIC, true)));
        assert_eq!(call.note(at(t0, 10)).unwrap().text, MIC_SILENT);
        // This computer's sound is lost as well: never "recording your voice only".
        call.apply(&DeviceNotice::Lost { channel: Channel::System }, at(t0, 11));
        assert_eq!(silent_looks(&mut call, t0, 11..=11, 0), [11]);
        call.apply(&DeviceNotice::Lost { channel: Channel::Mic }, at(t0, 12));
        assert_eq!(call.note(at(t0, 12)).unwrap().text, NO_DEVICES);
    }

    #[test]
    fn a_silent_microphone_is_said_in_the_window_s_language() {
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../../src/i18n/ur.json")).unwrap();
        let lines = [MIC_SILENT, MIC_SILENT_SHORT];
        let ur = crate::words::accept("ur", lines.iter().map(|k| (k.to_string(), catalogue[*k].clone())).collect());
        for line in lines {
            assert!(crate::words::KNOWN.contains(&format!("{line:?}")), "{line} in src/i18n/coreWords.json");
        }
        assert_eq!(crate::words::tr_in(&ur, MIC_SILENT), "آپ کا مائیکروفون کوئی آواز نہیں دے رہا: آپ کی آواز ریکارڈ نہیں ہو رہی۔ ترتیبات میں اپنا اصل مائیکروفون چنیں۔");
        assert_eq!(crate::words::tr_in(&ur, MIC_SILENT_SHORT), "مائیک چیک کریں");
    }

    #[test]
    fn a_device_switch_s_news_comes_before_no_sound_and_no_sound_is_said_in_the_window_s_language() {
        // A Bluetooth headset's profile switch is a few seconds of nothing: "Microphone changed to AirPods" says why.
        let now = Instant::now();
        let mut status = DeviceStatus::default();
        status.apply(&DeviceNotice::Moved { channel: Channel::Mic, name: Some("AirPods".into()) }, now);
        status.set_no_sound(Some((NO_SOUND_MIC, true)));
        assert_eq!(status.note(now + Duration::from_secs(5)).unwrap().text, "Microphone changed to AirPods. Still recording.");
        assert_eq!(status.note(now + MOVED_NOTE_FOR).unwrap().text, NO_SOUND_MIC, "still nothing once the news is old");
        // Its three lines are the core's, with their Urdu.
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../../src/i18n/ur.json")).unwrap();
        let lines = [NO_SOUND_MIC, NO_SOUND_COMPUTER, NO_SOUND_SHORT];
        let ur = crate::words::accept("ur", lines.iter().map(|k| (k.to_string(), catalogue[*k].clone())).collect());
        for line in lines {
            assert!(crate::words::KNOWN.contains(&format!("{line:?}")), "{line} in src/i18n/coreWords.json");
        }
        assert_eq!(crate::words::tr_in(&ur, NO_SOUND_MIC), "کوئی آواز نہیں آ رہی۔ مائیکروفون چیک کریں۔");
        assert_eq!(crate::words::tr_in(&ur, NO_SOUND_SHORT), "کوئی آواز نہیں آ رہی");
        // Said in the window's language: its line and its few words both.
        let words = crate::words::now();
        let note = status.note(now + MOVED_NOTE_FOR).unwrap();
        assert_eq!((note.text, note.short), (crate::words::tr_in(&words, NO_SOUND_MIC), Some(crate::words::tr_in(&words, NO_SOUND_SHORT))));
    }

    #[test]
    fn what_is_lost_is_said_in_the_window_s_language() {
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../../src/i18n/ur.json")).unwrap();
        let lines = [NO_DEVICES, NO_MICROPHONE, NO_COMPUTER_SOUND];
        let ur = crate::words::accept("ur", lines.iter().map(|k| (k.to_string(), catalogue[*k].clone())).collect());
        for line in lines {
            assert!(crate::words::KNOWN.contains(&format!("{line:?}")), "{line} in src/i18n/coreWords.json");
        }
        assert_eq!(crate::words::tr_in(&ur, NO_MICROPHONE), "مائیکروفون نہیں: صرف دوسری طرف کی آواز ریکارڈ ہو رہی ہے۔");
    }

    #[test]
    fn each_warning_says_which_device_it_is_about() {
        // The pill said "Check mic" for this computer's sound too: the core says which device it is.
        let now = Instant::now();
        let lost = |channels: &[Channel]| {
            let mut status = DeviceStatus::default();
            for channel in channels {
                status.apply(&DeviceNotice::Lost { channel: *channel }, now);
            }
            status.note(now).unwrap()
        };
        assert_eq!(lost(&[Channel::Mic]).device, Some("mic"), "{NO_MICROPHONE}");
        assert_eq!(lost(&[Channel::System]).device, Some("sound"), "{NO_COMPUTER_SOUND}");
        assert_eq!(lost(&[Channel::Mic, Channel::System]).device, Some("sound"), "{NO_DEVICES}");
        for (line, device) in [(NO_SOUND_MIC, "mic"), (NO_SOUND_COMPUTER, "sound")] {
            let mut quiet = DeviceStatus::default();
            quiet.set_no_sound(Some((line, false)));
            assert_eq!(quiet.note(now).unwrap().device, Some(device), "{line}");
        }
        // News is about no missing device.
        let mut news = DeviceStatus::default();
        news.apply(&DeviceNotice::Moved { channel: Channel::Mic, name: Some("AirPods".into()) }, now);
        assert_eq!(news.note(now).unwrap().device, None);
        assert_eq!(serde_json::to_value(lost(&[Channel::System])).unwrap()["device"], "sound", "the pill reads it");
    }

    #[test]
    fn the_first_open_says_nothing_and_a_new_device_says_where_it_went() {
        let t0 = Instant::now();
        let mut r = Reopener::new(Channel::Mic);
        assert_eq!(r.opened(t0, Some("MacBook Pro Microphone".into())), None);
        let (wait, notice) = r.failed(t0 + Duration::from_secs(60));
        assert_eq!((wait, notice), (FIRST_RETRY, None), "a quick switch waits a moment and says nothing yet");
        let back = r.opened(t0 + Duration::from_secs(61), Some("AirPods".into()));
        assert_eq!(back, Some(DeviceNotice::Moved { channel: Channel::Mic, name: Some("AirPods".into()) }));
    }

    #[test]
    fn opened_again_on_the_same_device_says_nothing() {
        let t0 = Instant::now();
        let mic = || Some("{mic-1}".to_string());
        let mut r = Reopener::new(Channel::Mic);
        assert_eq!(r.opened_on(t0, mic(), Some("USB Mic".into())), None, "the first open");
        let _ = r.failed(t0 + Duration::from_secs(60));
        assert_eq!(r.opened_on(t0 + Duration::from_secs(61), mic(), Some("USB Mic".into())), None, "a stall or a passing error is not \"changed to USB Mic\"");

        // A real change still says where it went, and going back does too.
        let _ = r.failed(t0 + Duration::from_secs(120));
        let moved = r.opened_on(t0 + Duration::from_secs(121), Some("{mic-2}".into()), Some("AirPods".into()));
        assert_eq!(moved, Some(DeviceNotice::Moved { channel: Channel::Mic, name: Some("AirPods".into()) }));
        let _ = r.failed(t0 + Duration::from_secs(180));
        let again = r.opened_on(t0 + Duration::from_secs(181), mic(), Some("USB Mic".into()));
        assert_eq!(again, Some(DeviceNotice::Moved { channel: Channel::Mic, name: Some("USB Mic".into()) }));
    }

    #[test]
    fn a_stream_with_no_device_of_its_own_has_nothing_to_say_when_it_opens_again() {
        let t0 = Instant::now();
        let mut r = Reopener::new(Channel::System);
        assert_eq!(r.opened_on(t0, None, None), None);
        let _ = r.failed(t0 + Duration::from_secs(60));
        assert_eq!(r.opened_on(t0 + Duration::from_secs(61), None, None), None);
    }

    #[test]
    fn a_device_lost_for_a_while_comes_back_with_its_news_even_if_it_is_the_same_one() {
        let t0 = Instant::now();
        let mic = || Some("{mic-1}".to_string());
        let mut r = Reopener::new(Channel::Mic);
        let _ = r.opened_on(t0, mic(), None);
        let _ = r.failed(t0 + Duration::from_secs(60));
        let (_, lost) = r.failed(t0 + Duration::from_secs(64));
        assert_eq!(lost, Some(DeviceNotice::Lost { channel: Channel::Mic }));
        let back = r.opened_on(t0 + Duration::from_secs(65), mic(), Some("USB Mic".into()));
        assert_eq!(back, Some(DeviceNotice::Back { channel: Channel::Mic, name: Some("USB Mic".into()) }));
    }

    #[test]
    fn a_stream_has_longer_for_its_first_packet_than_for_the_next() {
        assert_eq!(packet_limit(false), FIRST_PACKET_WITHIN);
        assert_eq!(packet_limit(true), STALL_AFTER);
        assert!(FIRST_PACKET_WITHIN > STALL_AFTER);
    }

    /// A microphone that opens every time and never delivers: the same id each time, so no "changed", and no silent
    /// recording either.
    #[test]
    fn a_microphone_that_keeps_delivering_nothing_is_said_once_and_its_return_too() {
        let t0 = Instant::now();
        let mic = || Some("{mic-1}".to_string());
        let mut r = Reopener::new(Channel::Mic);
        assert_eq!(r.opened_on(t0, mic(), None), None);
        assert_eq!(r.delivering(), None, "audio from the start: nothing to say");

        // It stops delivering: the first stall may be a hiccup.
        let first = t0 + Duration::from_secs(60);
        assert_eq!(r.stalled(first), None);
        let _ = r.failed(first);
        assert_eq!(r.opened_on(first + Duration::from_secs(1), mic(), None), None);

        // Still nothing from the next stream: now it is said, once.
        let second = first + FIRST_PACKET_WITHIN;
        assert_eq!(r.stalled(second), Some(DeviceNotice::Lost { channel: Channel::Mic }));
        let _ = r.failed(second);
        assert_eq!(r.opened_on(second + Duration::from_secs(1), mic(), None), None, "opening is not audio");
        assert_eq!(r.stalled(second + FIRST_PACKET_WITHIN), None, "no nagging");

        // Audio again.
        assert_eq!(r.delivering(), Some(DeviceNotice::Back { channel: Channel::Mic, name: None }));
        assert_eq!(r.delivering(), None, "once");

        // A hiccup later is a fresh start.
        let later = second + Duration::from_secs(300);
        assert_eq!(r.stalled(later), None);
    }

    #[test]
    fn a_stall_that_ends_before_it_was_said_stays_unsaid() {
        let t0 = Instant::now();
        let mut r = Reopener::new(Channel::Mic);
        assert_eq!(r.stalled(t0), None);
        assert_eq!(r.delivering(), None);
        assert_eq!(r.stalled(t0 + FIRST_PACKET_WITHIN), None, "the count starts again");
    }

    #[test]
    fn a_device_gone_for_a_while_is_said_once_and_its_return_too() {
        let t0 = Instant::now();
        let mut r = Reopener::new(Channel::Mic);
        r.opened(t0, None);
        assert_eq!(r.failed(t0 + Duration::from_secs(20)).1, None);
        assert_eq!(r.failed(t0 + Duration::from_secs(21)).1, None, "not yet");
        assert_eq!(r.failed(t0 + Duration::from_secs(24)).1, Some(DeviceNotice::Lost { channel: Channel::Mic }));
        assert_eq!(r.failed(t0 + Duration::from_secs(30)).1, None, "said once per loss");
        assert!(r.is_lost());
        let back = r.opened(t0 + Duration::from_secs(31), Some("Built-in".into()));
        assert_eq!(back, Some(DeviceNotice::Back { channel: Channel::Mic, name: Some("Built-in".into()) }));
        assert!(!r.is_lost());
        // A later loss is a new one.
        assert_eq!(r.failed(t0 + Duration::from_secs(50)).1, None);
        assert_eq!(r.failed(t0 + Duration::from_secs(54)).1, Some(DeviceNotice::Lost { channel: Channel::Mic }));
    }

    #[test]
    fn the_waits_grow_to_a_ceiling_and_start_over_after_a_healthy_stretch() {
        let t0 = Instant::now();
        let mut r = Reopener::new(Channel::System);
        let waits: Vec<Duration> = (0..6).map(|i| r.failed(t0 + Duration::from_millis(i)).0).collect();
        assert_eq!(waits[0], FIRST_RETRY);
        assert!(waits.windows(2).all(|w| w[1] >= w[0]));
        assert_eq!(*waits.last().unwrap(), LONGEST_RETRY);
        r.opened(t0, None);
        assert_eq!(r.failed(t0 + HEALTHY_AFTER).0, FIRST_RETRY, "ten good seconds forget the old trouble");
        r.opened(t0, None);
        assert!(r.failed(t0 + Duration::from_secs(1)).0 > FIRST_RETRY, "a stream that keeps dying keeps waiting longer");
    }

    #[test]
    fn process_loopback_gives_way_at_once_if_it_never_worked_and_only_after_retries_if_it_did() {
        assert!(fall_back_to_endpoint(false, 1));
        assert!(!fall_back_to_endpoint(true, 1));
        assert!(!fall_back_to_endpoint(true, 2));
        assert!(fall_back_to_endpoint(true, 3));
    }

    /// A pretend computer: its devices, whether opening works, what was opened.
    struct FakeHost {
        want: Route,
        fail_open: bool,
        packets: u64,
        rate_moved: bool,
        opened: Vec<Route>,
        closed: u32,
        /// What the open stream counted; a new one begins at nothing. None: a Mac on which a stop breaks nothing.
        counted: Option<Counted>,
        /// Which openings were quick ones.
        quick: Vec<bool>,
        /// Packets come only from a stream that is no mute one.
        mute: bool,
        /// The listener: the number that is wanted, how many there were, what it hears.
        listener: Option<u64>,
        listeners: u64,
        hears: Counted,
        /// It never answers.
        deaf: bool,
        /// How long an opening takes, and how many were tried.
        takes: Duration,
        tried: u32,
        /// The parts of the combined microphone "all": those that are there, those the open stream has, and whether they give nothing.
        parts: u32,
        opened_with: u32,
        gives_nothing: bool,
    }

    impl FakeHost {
        fn new(mic: Option<&str>, output: Option<&str>) -> Self {
            Self {
                want: Route { mic: mic.map(String::from), output: output.map(String::from) },
                fail_open: false,
                packets: 0,
                rate_moved: false,
                opened: Vec::new(),
                closed: 0,
                counted: Some(Counted::default()),
                quick: Vec::new(),
                mute: false,
                listener: None,
                listeners: 0,
                hears: Counted::default(),
                deaf: false,
                takes: Duration::ZERO,
                tried: 0,
                parts: 0,
                opened_with: 0,
                gives_nothing: false,
            }
        }
    }

    impl CaptureHost for FakeHost {
        type Stream = u32;
        fn want(&self) -> Route {
            self.want.clone()
        }
        fn open(&mut self, route: &Route) -> Result<u32, String> {
            self.tried += 1;
            if self.fail_open {
                return Err("no device".into());
            }
            self.opened.push(route.clone());
            self.opened_with = self.parts;
            self.quick.push(false);
            self.counted = self.counted.map(|_| Counted::default());
            self.packets = 0;
            Ok(self.opened.len() as u32)
        }
        fn open_quickly(&mut self, route: &Route) -> Result<u32, String> {
            let opened = self.open(route)?;
            self.quick.pop();
            self.quick.push(true);
            Ok(opened)
        }
        fn opened_at(&self, looked: Instant) -> Instant {
            looked + self.takes
        }
        fn beside(&mut self, _route: &Route, number: Option<u64>) -> Option<Counted> {
            if self.listener != number {
                (self.listener, self.hears) = (number, Counted::default());
                self.listeners += u64::from(number.is_some());
            }
            number.filter(|_| !self.deaf).map(|_| self.hears)
        }
        fn close(&mut self, _stream: u32) {
            self.closed += 1;
        }
        fn packets(&self, _stream: &u32) -> u64 {
            self.packets
        }
        fn rate_moved(&self, _stream: &u32) -> bool {
            self.rate_moved
        }
        fn parts_moved(&self, _stream: &u32) -> bool {
            self.parts != self.opened_with
        }
        fn look_at_mic(&mut self, _stream: &u32) {
            if self.gives_nothing && self.want.mic.as_deref() == Some("all") {
                self.want.mic = Some("usb".into());
            }
        }
        fn device_name(&self, id: &str) -> Option<String> {
            Some(format!("name of {id}"))
        }
        fn counted(&self, _stream: &u32) -> Option<Counted> {
            self.counted
        }
    }

    fn at(t0: Instant, seconds: u64) -> Instant {
        t0 + Duration::from_secs(seconds)
    }

    fn start(host: &FakeHost, t0: Instant) -> Supervisor<u32> {
        Supervisor::new(0, host.want(), true, true, t0)
    }

    /// The stream's tap in a pretend call in which the other person speaks all the time.
    #[derive(Clone, Copy, PartialEq)]
    enum Tap {
        Whole,
        Zeros,
    }

    /// The looks of these tenths of a second, as the Mac's watch has them. What the person is told meanwhile.
    fn looks(s: &mut Supervisor<u32>, host: &mut FakeHost, t0: Instant, tenths: std::ops::Range<u64>, tap: Tap) -> Vec<DeviceNotice> {
        let mut told = Vec::new();
        for tenth in tenths {
            if !host.mute {
                host.packets += 9;
                if let Some(counted) = &mut host.counted {
                    counted.brought_ms += 100;
                    counted.first_ns = counted.first_ns.max(1);
                    counted.clear_ms += if tap == Tap::Whole { 100 } else { 0 };
                }
            }
            hears_on(host);
            told.extend(s.look(host, t0 + Duration::from_millis(tenth * 100)));
        }
        told
    }

    /// The listener hears another tenth of a second.
    fn hears_on(host: &mut FakeHost) {
        host.hears = Counted { first_ns: 1, clear_ms: host.hears.clear_ms + 100, lasting_ms: host.hears.lasting_ms + 100, ..host.hears };
    }

    /// The sound stands still once more.
    fn stop(host: &mut FakeHost) {
        host.counted.as_mut().unwrap().stops += 1;
    }

    fn a_call() -> (Instant, FakeHost, Supervisor<u32>) {
        let (t0, host) = (Instant::now(), FakeHost::new(Some("mic"), Some("speakers")));
        let s = start(&host, t0);
        (t0, host, s)
    }

    /// These looks again with the times that a real stream has: the other person speaks all the time, and is heard from
    /// `clear` on, to now or to `until`.
    fn timed(s: &mut Supervisor<u32>, host: &mut FakeHost, t0: Instant, tenths: std::ops::Range<u64>, clear: u64, until: Option<u64>) {
        let ns = |tenth: u64| 1 + tenth * 100_000_000;
        for tenth in tenths {
            if let Some(counted) = &mut host.counted {
                if counted.first_ns == 0 {
                    counted.first_ns = ns(tenth - 1);
                }
                let from = clear.max((counted.first_ns - 1) / 100_000_000);
                counted.last_ns = ns(tenth);
                (counted.clear_from_ns, counted.clear_to_ns) = if until.is_some_and(|until| until < from) { (0, 0) } else { (ns(from), ns(until.unwrap_or(tenth))) };
            }
            (host.hears.clear_from_ns, host.hears.clear_to_ns) = (ns(clear), ns(tenth));
            let tap = if until.is_none() { Tap::Whole } else { Tap::Zeros };
            // The helper counts the milliseconds, and keeps the times.
            looks(s, host, t0, tenth..tenth + 1, tap);
        }
    }

    #[test]
    fn a_combined_microphone_that_gives_nothing_makes_room_for_another_one_and_the_person_reads_which() {
        let (t0, mut host) = (Instant::now(), FakeHost::new(Some("all"), Some("speakers")));
        let mut s = start(&host, t0);
        host.gives_nothing = true;
        let told = looks(&mut s, &mut host, t0, 0..100, Tap::Whole);
        assert_eq!(told, [DeviceNotice::Moved { channel: Channel::Mic, name: Some("name of usb".into()) }], "once");
        assert_eq!((host.opened.len(), host.closed, s.is_open()), (1, 1, true), "within a second, and the recording goes on");
    }

    #[test]
    fn where_both_meet_a_broken_side_beside_a_combined_microphone_is_opened_anew_once_and_the_microphone_stays() {
        for pulled in [None, Some(8), Some(11)] {
            let (t0, mut host) = (Instant::now(), FakeHost::new(Some("all"), Some("speakers")));
            (host.parts, host.opened_with) = (2, 2);
            let mut s = start(&host, t0);
            let mut told = looks(&mut s, &mut host, t0, 0..50, Tap::Whole);
            stop(&mut host);
            for tenth in 50..90 {
                if pulled.is_some_and(|after| tenth == 50 + after) { host.parts = 1; }
                let tap = if host.opened.is_empty() { Tap::Zeros } else { Tap::Whole };
                told.extend(looks(&mut s, &mut host, t0, tenth..tenth + 1, tap));
            }
            let first = host.opened.len();
            told.extend(looks(&mut s, &mut host, t0, 90..3_000, Tap::Whole));
            assert_eq!(told, [], "{pulled:?}: nobody is told of another microphone");
            assert!((1..=2).contains(&first) && host.opened.len() == first && s.is_open(), "{pulled:?}: {first} and then {}", host.opened.len());
            assert!(host.opened.iter().all(|route| route.mic.as_deref() == Some("all")) && (pulled.is_some() || (first == 1 && host.quick == [true])), "{pulled:?}: {:?}", host.quick);
        }
    }

    #[test]
    fn a_part_that_is_pulled_out_opens_the_stream_once_on_what_is_left_and_nobody_is_told_of_another_microphone() {
        let (t0, mut host) = (Instant::now(), FakeHost::new(Some("all"), Some("speakers")));
        (host.parts, host.opened_with) = (2, 2);
        let mut s = start(&host, t0);
        assert_eq!(looks(&mut s, &mut host, t0, 0..50, Tap::Whole), []);
        host.parts = 1;
        assert_eq!(looks(&mut s, &mut host, t0, 50..200, Tap::Whole), []);
        assert_eq!((host.opened.len(), host.closed), (1, 1));
        host.parts = 2;
        assert_eq!(looks(&mut s, &mut host, t0, 200..300, Tap::Whole), [], "plugged in again");
        assert_eq!((host.opened.len(), host.closed), (2, 2));
        // A recording of this computer's sound has no microphone whose parts matter.
        let mut note = Supervisor::new(0, host.want(), false, true, t0);
        (host.parts, host.opened) = (5, Vec::new());
        looks(&mut note, &mut host, t0, 0..50, Tap::Whole);
        assert_eq!(host.opened.len(), 0);
    }

    #[test]
    fn the_watch_hands_out_each_hole_once_from_the_stop_to_the_new_stream() {
        let (t0, mut host, mut s) = a_call();
        timed(&mut s, &mut host, t0, 1..50, 0, None);
        stop(&mut host);
        host.counted.as_mut().unwrap().stop_ns = 1 + 49 * 100_000_000;
        timed(&mut s, &mut host, t0, 50..62, 0, Some(49));
        assert_eq!((host.opened.len(), s.take_missing()), (1, vec![]), "it goes on until the new stream is heard");
        timed(&mut s, &mut host, t0, 62..80, 0, None);
        let holes = s.take_missing();
        let [hole] = holes[..] else { panic!("{holes:?}") };
        assert!(hole.from_ns == 1 + 49 * 100_000_000 && (1_000..1_400).contains(&hole.ms()), "{} ms", hole.ms());
        assert_eq!(s.take_missing(), []);
        // The recording stops while the next one goes on.
        stop(&mut host);
        host.counted.as_mut().unwrap().stop_ns = 1 + 79 * 100_000_000;
        host.fail_open = true;
        timed(&mut s, &mut host, t0, 80..92, 0, Some(79));
        s.take_stream();
        assert_eq!(s.take_missing().len(), 1);
    }

    #[test]
    fn the_hole_that_the_stop_ends_is_told_before_the_stream_closes_which_may_hang() {
        static TOLD: Mutex<Vec<&str>> = Mutex::new(Vec::new());
        let (t0, mut host, mut s) = a_call();
        timed(&mut s, &mut host, t0, 1..50, 0, None);
        stop(&mut host);
        host.counted.as_mut().unwrap().stop_ns = 1 + 49 * 100_000_000;
        host.fail_open = true;
        timed(&mut s, &mut host, t0, 50..54, 0, Some(49));
        host.hears.clear_to_ns += 1_500_000_000;
        s.missing.look(host.counted.unwrap(), Some(host.hears));
        let over = AtomicBool::new(true);
        watch(host, s, &over, &AtomicBool::new(false), &DeviceLog::default(), |holes| TOLD.lock().unwrap().extend(holes.iter().map(|_| "a hole")), |_| TOLD.lock().unwrap().push("closed"));
        assert_eq!(*TOLD.lock().unwrap(), ["a hole", "closed"]);
    }

    #[test]
    fn an_other_side_that_a_stop_broke_is_opened_anew_on_the_same_devices_and_nobody_is_told() {
        let (t0, mut host, mut s) = a_call();
        assert_eq!(looks(&mut s, &mut host, t0, 0..50, Tap::Zeros), []);
        assert_eq!((host.closed, host.opened.len(), host.listeners), (0, 0, 0), "nothing stood still");
        stop(&mut host);
        assert_eq!(looks(&mut s, &mut host, t0, 50..62, Tap::Zeros), []);
        assert_eq!((host.closed, host.opened.clone(), s.is_open()), (1, vec![host.want()], true), "closed and open again in the same look");
        assert_eq!((host.quick.clone(), host.listeners), (vec![true], 1));
        assert_eq!(looks(&mut s, &mut host, t0, 62..3_000, Tap::Whole), []);
        assert_eq!((host.closed, host.listener), (1, None), "once, and the listener is gone");
        // A headset an hour later is a change of devices like any other.
        host.want = Route { mic: Some("airpods".into()), output: Some("airpods".into()) };
        assert_eq!(looks(&mut s, &mut host, t0, 3_000..3_100, Tap::Whole).len(), 2);
        assert_eq!(host.quick, [true, false]);
        // The rate of the same device moves, after another opening of ours.
        stop(&mut host);
        looks(&mut s, &mut host, t0, 3_100..3_130, Tap::Zeros);
        looks(&mut s, &mut host, t0, 3_130..3_200, Tap::Whole);
        host.rate_moved = true;
        looks(&mut s, &mut host, t0, 3_200..3_210, Tap::Whole);
        host.rate_moved = false;
        assert_eq!(host.quick, [true, false, true, false], "with the time it always had");
    }

    #[test]
    fn a_device_that_does_not_open_is_tried_at_each_full_second_as_before() {
        for counted in [None, Some(Counted::default())] {
            let (t0, mut host, mut s) = a_call();
            (host.counted, host.fail_open) = (counted, true);
            host.want.mic = Some("airpods".into());
            let mut tried = Vec::new();
            for tenth in 1..=200 {
                let before = host.tried;
                looks(&mut s, &mut host, t0, tenth..tenth + 1, Tap::Whole);
                tried.extend((host.tried != before).then_some(tenth));
            }
            assert!(tried.len() > 5 && tried.iter().all(|tenth| tenth % 10 == 0), "{tried:?}");
        }
    }

    #[test]
    fn a_healthy_recording_keeps_its_stream_through_every_stop() {
        let (t0, mut host, mut s) = a_call();
        for minute in 0..30 {
            stop(&mut host);
            assert_eq!(looks(&mut s, &mut host, t0, minute * 600..(minute + 1) * 600, Tap::Whole), []);
        }
        assert_eq!((host.closed, host.opened.len(), host.listeners), (0, 0, 0));
    }

    #[test]
    fn nothing_opens_for_a_stop_where_it_breaks_nothing_or_nobody_is_recorded_but_our_user() {
        // macOS 14, 15 and 27.
        let (t0, mut host, mut s) = a_call();
        host.counted = None;
        looks(&mut s, &mut host, t0, 0..1_000, Tap::Zeros);
        // Another device there: opened once, as always, and nobody listens.
        host.want.output = Some("hdmi".into());
        looks(&mut s, &mut host, t0, 1_000..2_000, Tap::Zeros);
        assert_eq!((host.closed, host.quick.clone(), host.listeners), (1, vec![false], 0));
        let (t0, mut host, _) = a_call();
        let mut s = Supervisor::new(0, host.want(), true, false, t0);
        stop(&mut host);
        looks(&mut s, &mut host, t0, 0..1_000, Tap::Zeros);
        assert_eq!((host.closed, host.opened.len(), host.listeners), (0, 0, 0));
    }

    #[test]
    fn a_stream_on_another_device_is_watched_too_and_opens_no_second_time_when_it_is_whole() {
        for (tap, opened) in [(Tap::Whole, vec![false]), (Tap::Zeros, vec![false, true])] {
            let (t0, mut host, mut s) = a_call();
            looks(&mut s, &mut host, t0, 0..7, Tap::Whole);
            stop(&mut host);
            host.want = Route { mic: Some("airpods".into()), output: Some("airpods".into()) };
            assert_eq!(looks(&mut s, &mut host, t0, 7..10, Tap::Zeros).len(), 2, "both sides moved, told once");
            assert_eq!(looks(&mut s, &mut host, t0, 10..90, tap), []);
            assert_eq!(host.quick, opened);
        }
        // The devices changed and only the stop shows it: the new stream is on the new ones, and that is told.
        let (t0, mut host, mut s) = a_call();
        looks(&mut s, &mut host, t0, 0..14, Tap::Whole);
        stop(&mut host);
        looks(&mut s, &mut host, t0, 14..22, Tap::Zeros);
        host.want.mic = Some("airpods".into());
        assert_eq!(looks(&mut s, &mut host, t0, 22..28, Tap::Zeros), [DeviceNotice::Moved { channel: Channel::Mic, name: Some("name of airpods".into()) }]);
        assert_eq!(host.quick, [false], "before the devices' own look, and with all the time a new device needs");
    }

    #[test]
    fn an_opening_that_fails_after_a_stop_is_tried_again_after_a_quarter_of_a_second() {
        let broken_in_the_end = |tenth: u64| {
            let (t0, mut host, mut s) = a_call();
            looks(&mut s, &mut host, t0, 0..10, Tap::Whole);
            stop(&mut host);
            host.fail_open = true;
            let closed = (10..tenth).find(|&tenth| {
                looks(&mut s, &mut host, t0, tenth..tenth + 1, Tap::Zeros);
                !s.is_open()
            });
            (t0, host, s, closed.expect("closed"))
        };
        let (t0, mut host, mut s, closed) = broken_in_the_end(30);
        host.fail_open = false;
        assert_eq!(looks(&mut s, &mut host, t0, closed + 1..closed + 3, Tap::Zeros), []);
        assert!(!s.is_open());
        assert_eq!(looks(&mut s, &mut host, t0, closed + 3..closed + 4, Tap::Zeros), [], "nobody is told");
        assert!(s.is_open(), "not at the next full second");
        looks(&mut s, &mut host, t0, closed + 4..1_000, Tap::Whole);
        assert_eq!((host.closed, host.quick.clone()), (1, vec![true]));
        // It keeps failing: two quick ones, then like any other device that does not open, and the person is told.
        let (t0, mut host, mut s, closed) = broken_in_the_end(30);
        assert_eq!(looks(&mut s, &mut host, t0, closed + 1..100, Tap::Zeros).len(), 2, "both sides are lost");
        host.fail_open = false;
        looks(&mut s, &mut host, t0, 100..140, Tap::Whole);
        assert_eq!(host.quick, [false]);
    }

    #[test]
    fn a_device_that_needs_long_for_its_first_packet_is_opened_two_times_after_a_stop_and_not_three_times() {
        // The first one gets up to three seconds: the devices are looked at once a second.
        for (needs, times) in [(15, 1), (35, 2), (90, 2)] {
            let (t0, mut host, mut s) = a_call();
            stop(&mut host);
            let (mut opened, mut at, mut missing) = (0, 0, 0);
            for tenth in 0..400 {
                host.mute = opened > 0 && tenth < at + needs;
                missing += u64::from(host.mute);
                assert_eq!(looks(&mut s, &mut host, t0, tenth..tenth + 1, if opened == 0 { Tap::Zeros } else { Tap::Whole }), [], "{needs}");
                if host.opened.len() != opened {
                    (opened, at) = (host.opened.len(), tenth + 1);
                }
            }
            assert_eq!(host.quick, vec![true; times], "{needs} tenths");
            assert!(missing <= 30 + needs, "{needs}: the microphone was away for {missing}");
        }
    }

    #[test]
    fn a_headset_whose_rate_moves_with_the_stop_has_all_the_time_it_needs() {
        let (t0, mut host, mut s) = a_call();
        looks(&mut s, &mut host, t0, 0..11, Tap::Whole);
        stop(&mut host);
        // The devices' own look at the full second has just gone by when it moves.
        looks(&mut s, &mut host, t0, 11..20, Tap::Zeros);
        assert_eq!(host.closed, 0);
        host.rate_moved = true;
        looks(&mut s, &mut host, t0, 20..29, Tap::Zeros);
        assert_eq!(host.quick, [false], "opened before the next full second, and in the usual way");
    }

    #[test]
    fn no_quick_opening_is_left_over_for_a_device_that_has_just_changed() {
        let (t0, mut host, mut s) = a_call();
        looks(&mut s, &mut host, t0, 0..14, Tap::Whole);
        stop(&mut host);
        looks(&mut s, &mut host, t0, 14..22, Tap::Zeros);
        host.want.mic = Some("airpods".into());
        let opened = (22..28).find(|&tenth| {
            looks(&mut s, &mut host, t0, tenth..tenth + 1, Tap::Zeros);
            !host.opened.is_empty()
        });
        assert_eq!(host.quick, [false]);
        // It needs eleven seconds, and gets the same time again.
        host.mute = true;
        looks(&mut s, &mut host, t0, opened.unwrap() + 1..180, Tap::Zeros);
        assert_eq!(host.quick, [false, false]);
    }

    #[test]
    fn a_stream_that_opened_after_a_stop_and_stays_mute_is_given_up_after_two_seconds() {
        let (t0, mut host, mut s) = a_call();
        stop(&mut host);
        let opened = (0..30).find(|&tenth| {
            looks(&mut s, &mut host, t0, tenth..tenth + 1, Tap::Zeros);
            !host.opened.is_empty()
        });
        let opened = opened.expect("opened anew");
        host.mute = true;
        looks(&mut s, &mut host, t0, opened + 1..opened + 19, Tap::Zeros);
        assert_eq!(host.quick, [true], "a device may need a moment");
        looks(&mut s, &mut host, t0, opened + 19..opened + 31, Tap::Zeros);
        assert_eq!(host.quick, [true, true], "given up within three seconds");
        looks(&mut s, &mut host, t0, opened + 31..opened + 140, Tap::Zeros);
        assert_eq!(host.quick, [true, true, false], "then like any other, which has ten");
        host.mute = false;
        looks(&mut s, &mut host, t0, opened + 140..3_000, Tap::Whole);
        assert_eq!(host.opened.len(), 3);
        // One that brings sound is like any other from then on: a pause of three seconds is nothing.
        let (t0, mut host, mut s) = a_call();
        stop(&mut host);
        looks(&mut s, &mut host, t0, 0..30, Tap::Zeros);
        let opened = host.opened.len();
        looks(&mut s, &mut host, t0, 30..50, Tap::Whole);
        host.mute = true;
        looks(&mut s, &mut host, t0, 50..80, Tap::Whole);
        assert_eq!(host.opened.len(), opened);
    }

    #[test]
    fn a_stream_that_opened_without_its_other_side_is_opened_again_when_the_listener_hears_it() {
        // The microphone records on when the tap cannot open (`open_keeping_mic`); then only its blocks are counted.
        let (t0, mut host, mut s) = a_call();
        stop(&mut host);
        looks(&mut s, &mut host, t0, 0..12, Tap::Zeros);
        assert_eq!(host.opened.len(), 1);
        for tenth in 12..200 {
            host.packets += 9;
            host.counted = Some(Counted { brought_ms: tenth * 100, first_ns: 1, ..Counted::default() });
            hears_on(&mut host);
            s.look(&mut host, t0 + Duration::from_millis(tenth * 100));
            if host.opened.len() == 2 {
                assert!(tenth <= 116, "ten seconds after the one before, which was at 1.1 s");
                return;
            }
        }
        panic!("never opened again");
    }

    #[test]
    fn a_listener_that_never_answers_leaves_the_recording_alone() {
        let (t0, mut host, mut s) = a_call();
        host.deaf = true;
        for minute in 0..30 {
            stop(&mut host);
            assert_eq!(looks(&mut s, &mut host, t0, minute * 600..(minute + 1) * 600, Tap::Zeros), []);
        }
        assert_eq!((host.closed, host.opened.len()), (0, 0));
        assert!(host.listeners > 30, "it is tried again: {}", host.listeners);
        host.deaf = false;
        looks(&mut s, &mut host, t0, 18_000..18_400, Tap::Zeros);
        assert!(host.closed > 0, "and heals it when it answers");
    }

    #[test]
    fn a_listener_lives_only_beside_an_open_stream_whose_other_side_can_break() {
        let listening = || {
            let (t0, mut host, mut s) = a_call();
            host.deaf = true;
            stop(&mut host);
            looks(&mut s, &mut host, t0, 0..20, Tap::Zeros);
            assert!(host.listener.is_some());
            (t0, host, s)
        };
        // The tap is held back, or this stream has none: there is nothing to heal.
        let (t0, mut host, mut s) = listening();
        host.counted = None;
        looks(&mut s, &mut host, t0, 20..21, Tap::Zeros);
        assert_eq!(host.listener, None);
        // The devices are gone, and nothing can open.
        let (t0, mut host, mut s) = listening();
        (host.want, host.fail_open) = (Route::default(), true);
        looks(&mut s, &mut host, t0, 20..32, Tap::Zeros);
        assert_eq!((s.is_open(), host.listener), (false, None));
        looks(&mut s, &mut host, t0, 32..600, Tap::Zeros);
        assert_eq!(host.listener, None);
        // Try again.
        let (t0, mut host, mut s) = listening();
        host.fail_open = true;
        s.restart(&mut host, t0 + Duration::from_millis(2_000));
        looks(&mut s, &mut host, t0, 20..21, Tap::Zeros);
        assert_eq!(host.listener, None);
    }

    #[test]
    fn an_opening_that_takes_long_uses_up_none_of_the_stream_s_own_time() {
        // Three seconds, and then a second and a half to its first packet: no second opening.
        let (t0, mut host, mut s) = a_call();
        host.takes = Duration::from_secs(3);
        stop(&mut host);
        let opened = (0..30).find(|&tenth| {
            looks(&mut s, &mut host, t0, tenth..tenth + 1, Tap::Zeros);
            !host.opened.is_empty()
        });
        let there = opened.expect("opened anew") + 30;
        host.mute = true;
        looks(&mut s, &mut host, t0, there..there + 15, Tap::Zeros);
        host.mute = false;
        looks(&mut s, &mut host, t0, there + 15..there + 25, Tap::Zeros);
        assert_eq!(host.quick, [true]);
        // It did not help: the ten seconds to the next one count from there too.
        let next = (there + 25..3_000).find(|&tenth| {
            looks(&mut s, &mut host, t0, tenth..tenth + 1, Tap::Zeros);
            host.opened.len() == 2
        });
        assert!((there + 100..there + 106).contains(&next.expect("opened again")), "{next:?} after {there}");
    }

    #[test]
    fn a_headset_that_comes_with_a_stop_has_ten_seconds_for_its_first_packet() {
        let (t0, mut host, mut s) = a_call();
        looks(&mut s, &mut host, t0, 0..11, Tap::Whole);
        stop(&mut host);
        looks(&mut s, &mut host, t0, 11..13, Tap::Zeros);
        host.want = Route { mic: Some("airpods".into()), output: Some("airpods".into()) };
        let opened = (13..40).find(|&tenth| {
            looks(&mut s, &mut host, t0, tenth..tenth + 1, Tap::Zeros);
            !host.opened.is_empty()
        });
        let opened = opened.expect("opened on the headset");
        host.mute = true;
        looks(&mut s, &mut host, t0, opened + 1..opened + 90, Tap::Zeros);
        host.mute = false;
        looks(&mut s, &mut host, t0, opened + 90..opened + 600, Tap::Whole);
        assert_eq!((host.opened.clone(), host.quick.clone()), (vec![host.want()], vec![false]), "opened once, and left alone");
    }

    #[test]
    fn nothing_changes_nothing_happens() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("mic"), Some("speakers"));
        let mut s = start(&host, t0);
        for second in 1..4 {
            host.packets += 100;
            assert!(s.tick(&mut host, at(t0, second)).is_empty());
        }
        assert_eq!((host.opened.len(), host.closed), (0, 0));
    }

    #[test]
    fn a_headset_connecting_moves_the_recording_to_it_and_says_so() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("built-in"), Some("speakers"));
        let mut s = start(&host, t0);
        host.want = Route { mic: Some("airpods".into()), output: Some("airpods".into()) };
        let notices = s.tick(&mut host, at(t0, 1));
        assert_eq!(host.closed, 1, "the old stream went");
        assert_eq!(host.opened, vec![host.want.clone()], "the new one is on the headset");
        assert_eq!(
            notices,
            vec![
                DeviceNotice::Moved { channel: Channel::Mic, name: Some("name of airpods".into()) },
                DeviceNotice::Moved { channel: Channel::System, name: Some("name of airpods".into()) },
            ]
        );
        assert!(s.tick(&mut host, at(t0, 2)).is_empty(), "settled");
    }

    #[test]
    fn only_the_side_that_changed_is_told() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("built-in"), Some("speakers"));
        let mut s = start(&host, t0);
        host.want.output = Some("hdmi".into());
        let notices = s.tick(&mut host, at(t0, 1));
        assert_eq!(notices, vec![DeviceNotice::Moved { channel: Channel::System, name: Some("name of hdmi".into()) }]);
    }

    #[test]
    fn the_last_microphone_going_keeps_the_other_side_recording_and_says_so() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("usb"), Some("speakers"));
        let mut s = start(&host, t0);
        host.want.mic = None;
        assert!(s.tick(&mut host, at(t0, 20)).is_empty(), "a moment first: it may be a switch");
        assert!(s.is_open(), "the system channel goes on");
        assert_eq!(host.opened.last().unwrap().mic, None);
        // Still none a few seconds later: said once.
        let mut said = Vec::new();
        for second in 21..30 {
            host.packets += 100;
            said.extend(s.tick(&mut host, at(t0, second)));
        }
        assert_eq!(said, vec![DeviceNotice::Lost { channel: Channel::Mic }]);
        host.want.mic = Some("usb".into());
        let notices = s.tick(&mut host, at(t0, 30));
        assert_eq!(notices, vec![DeviceNotice::Back { channel: Channel::Mic, name: Some("name of usb".into()) }]);
    }

    #[test]
    fn a_stream_that_never_delivers_is_said_once_and_its_return_too() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("mic"), Some("speakers"));
        let mut s = start(&host, t0);
        for second in 1..10 {
            assert!(s.tick(&mut host, at(t0, second)).is_empty());
            assert_eq!(host.closed, 0, "a first packet gets time: macOS may be asking for permission");
        }
        let mut said = Vec::new();
        for second in 10..=25 {
            said.extend(s.tick(&mut host, at(t0, second)));
        }
        assert!(host.closed >= 2, "it keeps trying");
        assert_eq!(said, vec![DeviceNotice::Lost { channel: Channel::Mic }, DeviceNotice::Lost { channel: Channel::System }]);
        host.packets = 7;
        let back = s.tick(&mut host, at(t0, 26));
        assert_eq!(back, vec![DeviceNotice::Back { channel: Channel::Mic, name: None }, DeviceNotice::Back { channel: Channel::System, name: None }]);
    }

    #[test]
    fn when_nothing_can_open_it_keeps_trying_says_so_and_comes_back() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("mic"), Some("speakers"));
        let mut s = start(&host, t0);
        host.want.output = Some("gone".into());
        host.fail_open = true;
        let mut lost = Vec::new();
        for second in 20..30 {
            lost.extend(s.tick(&mut host, at(t0, second)));
        }
        assert!(!s.is_open());
        assert!(lost.contains(&DeviceNotice::Lost { channel: Channel::System }), "{lost:?}");
        assert!(lost.contains(&DeviceNotice::Lost { channel: Channel::Mic }), "{lost:?}");
        assert_eq!(lost.len(), 2, "said once each: {lost:?}");
        host.fail_open = false;
        let back = s.tick(&mut host, at(t0, 40));
        assert!(s.is_open(), "it recovered by itself");
        assert_eq!(back.len(), 2);
        assert!(back.iter().all(|n| matches!(n, DeviceNotice::Back { .. })), "{back:?}");
    }

    #[test]
    fn a_stream_that_stops_delivering_is_opened_again() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("mic"), Some("speakers"));
        let mut s = start(&host, t0);
        host.packets = 10;
        assert!(s.tick(&mut host, at(t0, 1)).is_empty());
        for second in 2..5 {
            assert!(s.tick(&mut host, at(t0, second)).is_empty());
            assert_eq!(host.closed, 0, "not yet at {second} s");
        }
        s.tick(&mut host, at(t0, 5));
        assert_eq!((host.closed, host.opened.len()), (1, 1), "four seconds without a packet: reopened");
    }

    #[test]
    fn a_sample_rate_moved_by_a_bluetooth_profile_reopens_without_news() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(Some("airpods"), Some("airpods"));
        let mut s = start(&host, t0);
        host.rate_moved = true;
        let notices = s.tick(&mut host, at(t0, 1));
        assert_eq!((host.closed, host.opened.len()), (1, 1), "the stream reads the new rate");
        assert!(notices.is_empty(), "the same devices: nothing to tell");
    }

    #[test]
    fn a_voice_note_of_this_computer_s_sound_ignores_the_microphone() {
        let t0 = Instant::now();
        let mut host = FakeHost::new(None, Some("speakers"));
        let mut s: Supervisor<u32> = Supervisor::new(0, host.want(), false, true, t0);
        host.want.mic = Some("airpods".into());
        host.packets = 1;
        assert!(s.tick(&mut host, at(t0, 1)).is_empty());
        assert_eq!(host.closed, 0);
    }

    #[test]
    fn the_person_is_told_what_is_missing_until_it_returns_and_news_for_a_few_seconds() {
        let t0 = Instant::now();
        let mut status = DeviceStatus::default();
        assert_eq!(status.note(t0), None);
        status.apply(&DeviceNotice::Moved { channel: Channel::Mic, name: Some("AirPods Pro".into()) }, t0);
        let note = status.note(t0).unwrap();
        assert!(note.text.contains("AirPods Pro") && !note.warning);
        assert_eq!(status.note(t0 + MOVED_NOTE_FOR), None, "news goes away");

        status.apply(&DeviceNotice::Lost { channel: Channel::Mic }, t0);
        let note = status.note(t0 + Duration::from_secs(600)).unwrap();
        assert!(note.warning && note.text.contains("other side only"), "stays while it is missing: {note:?}");
        status.apply(&DeviceNotice::Lost { channel: Channel::System }, t0);
        assert!(status.note(t0).unwrap().text.contains("until one returns"));
        status.apply(&DeviceNotice::Back { channel: Channel::Mic, name: None }, t0);
        assert!(status.note(t0).unwrap().text.contains("your voice only"));
        let later = t0 + Duration::from_secs(1);
        status.apply(&DeviceNotice::Back { channel: Channel::System, name: Some("Speakers".into()) }, later);
        let note = status.note(later).unwrap();
        assert!(!note.warning && note.text.contains("Speakers"));
    }

    #[test]
    fn a_headset_taking_over_both_sides_is_told_by_its_microphone() {
        let t0 = Instant::now();
        let mut status = DeviceStatus::default();
        status.apply(&DeviceNotice::Moved { channel: Channel::Mic, name: Some("AirPods Pro".into()) }, t0);
        status.apply(&DeviceNotice::Moved { channel: Channel::System, name: Some("AirPods Pro".into()) }, t0);
        assert!(status.note(t0).unwrap().text.starts_with("Microphone changed"));
        // Later news of the other side is its own.
        let later = t0 + Duration::from_secs(1);
        status.apply(&DeviceNotice::Moved { channel: Channel::System, name: Some("HDMI".into()) }, later);
        assert!(status.note(later).unwrap().text.starts_with("Sound output changed to HDMI"));
    }

    #[test]
    fn a_move_to_where_the_call_plays_is_its_own_line_for_3_s_and_only_when_the_device_changed() {
        use crate::audio::sound_route::{Bus, DeviceKind};
        let t0 = Instant::now();
        let usb_headset = DeviceKind { form_factor: Some(5), bus: Bus::Usb };
        let mut r = Reopener::new(Channel::System);
        assert_eq!(r.opened_on(t0, Some("{speakers}".into()), Some("Speakers (Realtek Audio)".into())), None, "the first open");
        // Moved while it ran (no failure, no wait): its own news, never "Sound output changed".
        let moved = r.followed_to(t0 + Duration::from_secs(30), Some("{headset}".into()), Some("Headset (Jabra Evolve2)".into()), usb_headset);
        assert_eq!(moved, Some(DeviceNotice::Followed { name: Some("Headset (Jabra Evolve2)".into()), device_kind: usb_headset }));
        assert_eq!(r.failures(), 0, "not a failure: the next real one waits only the first wait");
        assert_eq!(r.failed(t0 + Duration::from_secs(60)).0, FIRST_RETRY);
        // Onto the device it is on already: nothing to say.
        let mut same = Reopener::new(Channel::System);
        let _ = same.opened_on(t0, Some("{headset}".into()), None);
        assert_eq!(same.followed_to(t0 + Duration::from_secs(1), Some("{headset}".into()), Some("Headset".into()), usb_headset), None);

        // The pill says it for 3 s, as news (no warning, no device to check), marked as the follow's.
        let mut status = DeviceStatus::default();
        status.apply(moved.as_ref().unwrap(), t0);
        let note = status.note(t0 + Duration::from_millis(2_900)).expect("said");
        assert_eq!(
            note,
            DeviceNote {
                text: "Now using Headset (Jabra Evolve2) for their voice".into(),
                short: None,
                warning: false,
                device: None,
                followed: true,
                name: Some("Headset (Jabra Evolve2)".into()),
            }
        );
        assert_eq!(status.note(t0 + FOLLOWED_NOTE_FOR), None, "gone after 3 s");
        assert_eq!(FOLLOWED_NOTE_FOR, Duration::from_secs(3));
        let json = serde_json::to_value(&note).unwrap();
        assert_eq!(json["followed"], true, "the pill reads it");
        assert_eq!(json["name"], "Headset (Jabra Evolve2)", "the pill cuts the name, not the sentence");
        let other = serde_json::to_value(DeviceNote { followed: false, name: None, ..note.clone() }).unwrap();
        assert!(other.get("followed").is_none() && other.get("name").is_none(), "other notes as before");
        // Every other news says no name: the pill shows it as before.
        let mut moved_status = DeviceStatus::default();
        moved_status.apply(&DeviceNotice::Moved { channel: Channel::System, name: Some("Speakers".into()) }, t0);
        let said = moved_status.note(t0).unwrap();
        assert!(!said.followed && said.name.is_none(), "{said:?}");
        // A device without a name to say: logged, nothing on the pill.
        let mut quiet = DeviceStatus::default();
        quiet.apply(&DeviceNotice::Followed { name: Some("  ".into()), device_kind: usb_headset }, t0);
        assert_eq!(quiet.note(t0), None);
        // A lost side is still the line while it is lost.
        status.apply(&DeviceNotice::Lost { channel: Channel::System }, t0);
        assert!(status.note(t0).unwrap().warning);
        // Never the words the person isn't shown, in either language.
        for word in ["output", "endpoint", "loopback"] {
            assert!(!FOLLOWED_LINE.to_lowercase().contains(word), "{word}");
        }
    }

    #[test]
    fn the_follow_line_is_said_in_urdu_with_the_device_s_name_isolated() {
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../../src/i18n/ur.json")).unwrap();
        assert!(crate::words::KNOWN.contains(&format!("{FOLLOWED_LINE:?}")), "in src/i18n/coreWords.json");
        let ur = crate::words::accept("ur", [(FOLLOWED_LINE.to_string(), catalogue[FOLLOWED_LINE].clone())].into());
        let name = "Headset (Jabra Evolve2)";
        // The whole name in one isolate (U+2068 … U+2069), so its brackets and numbers keep their place in the line.
        assert_eq!(crate::words::tr_with_in(&ur, FOLLOWED_LINE, &[("device", name)]), "ان کی آواز اب \u{2068}Headset (Jabra Evolve2)\u{2069} سے");
        assert_eq!(crate::words::tr_with_in(&crate::words::Words::default(), FOLLOWED_LINE, &[("device", name)]), "Now using Headset (Jabra Evolve2) for their voice");
    }

    #[test]
    fn the_log_never_names_a_device() {
        let line = DeviceNotice::Moved { channel: Channel::Mic, name: Some("Ayesha's AirPods".into()) }.log_line();
        assert!(line.contains("Mic") && !line.contains("Ayesha"), "{line}");
        let kind = crate::audio::sound_route::DeviceKind { form_factor: Some(3), bus: crate::audio::sound_route::Bus::Bluetooth };
        let line = DeviceNotice::Followed { name: Some("Ayesha's AirPods".into()), device_kind: kind }.log_line();
        assert_eq!(line, "System capture moved to the device the call app plays on (Bluetooth headphones); the recording goes on");
        let log = DeviceLog::default();
        log.push(DeviceNotice::Lost { channel: Channel::Mic });
        assert_eq!(log.take().len(), 1);
        assert!(log.take().is_empty(), "taken once");
    }
}
