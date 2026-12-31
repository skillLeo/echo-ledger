//! Windows capture via the `wasapi` crate (docs/research/desktop-audio-native.md §2).
//! System audio: process loopback EXCLUDING our own process tree (build ≥ 20348), else endpoint loopback of one render
//! device: the one the call app plays on, else the default one (`sound_route`, Windows 10). Mic: the chosen microphone
//! (`inputDevice`) while connected, else the default communications capture device. Both request 16 kHz mono f32 with
//! AUTOCONVERTPCM, event-driven shared mode, and timestamps from GetBuffer's QPC position (100 ns units).

use std::collections::HashMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{Sender, SyncSender};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use wasapi::{AudioClient, DeviceEnumerator, Direction, Role, SampleType, StreamMode, WaveFormat, initialize_mta};

use super::{CaptureBackend, Streams, supports_process_loopback};
use crate::audio::device_look::DeviceLook;
use crate::audio::devices::{DeviceLog, DeviceNotice, Reopener, fall_back_to_endpoint, packet_limit};
use crate::audio::in_time::{CLOSES_WITHIN, WayIn, ends_within};
pub(crate) use crate::audio::sound_route::descends_from;
use crate::audio::sound_route::{self, Defaults, DeviceKind, Following, Listen, Looker, PlayDevice, Session, SoundRoutes, Step};
use crate::audio::types::{AudioChunk, BackendKind, CaptureError, Channel, TARGET_RATE};

/// Windows build number via RtlGetVersion (GetVersionEx lies to unmanifested apps).
pub fn os_build() -> Option<u32> {
    use windows::Wdk::System::SystemServices::RtlGetVersion;
    use windows::Win32::System::SystemInformation::OSVERSIONINFOW;
    let mut info = OSVERSIONINFOW { dwOSVersionInfoSize: std::mem::size_of::<OSVERSIONINFOW>() as u32, ..Default::default() };
    if unsafe { RtlGetVersion(&mut info) }.is_ok() { Some(info.dwBuildNumber) } else { None }
}

/// The running recording's process loopback failed and it records through endpoint loopback (all system sound) now.
static FELL_BACK: AtomicBool = AtomicBool::new(false);

/// Debug builds only: `1` records their voice as Windows 10 does (one device, the call app's) on any build, to try the
/// follow on Windows 11 and in CI, whose Server 2022 has process loopback ([`forced_windows_10`]).
pub const WINDOWS_10_SOUND_ENV: &str = "ECHOLEDGER_DEBUG_WINDOWS_10_SOUND";

/// Whether a debug build was asked to record their voice the Windows 10 way ([`WINDOWS_10_SOUND_ENV`]); a release build
/// never is.
pub fn forced_windows_10() -> bool {
    cfg!(debug_assertions) && std::env::var(WINDOWS_10_SOUND_ENV).is_ok_and(|v| v == "1")
}

pub fn fell_back() -> bool {
    FELL_BACK.load(Ordering::SeqCst)
}

pub struct WindowsBackend {
    kind: BackendKind,
    stop: Arc<AtomicBool>,
    way: WayIn,
    threads: Vec<JoinHandle<()>>,
    log: DeviceLog,
}

impl WindowsBackend {
    pub fn start(streams: Streams, tx: Sender<AudioChunk>) -> Result<Self, CaptureError> {
        let process_loopback = os_build().is_some_and(supports_process_loopback);
        // A debug build asked to record their voice the Windows 10 way does so on any build (never a release build).
        let process_loopback = process_loopback && !forced_windows_10();
        Self::open(streams, tx, process_loopback)
    }

    /// This computer's speakers as a whole (endpoint loopback, as Windows 10 records), whatever this Windows can do: the
    /// Windows check hears the test tone EchoLedger plays itself, which process loopback leaves out.
    pub fn start_endpoint(streams: Streams, tx: Sender<AudioChunk>) -> Result<Self, CaptureError> {
        Self::open(streams, tx, false)
    }

    fn open(streams: Streams, tx: Sender<AudioChunk>, process_loopback: bool) -> Result<Self, CaptureError> {
        let stop = Arc::new(AtomicBool::new(false));
        let kind = if process_loopback { BackendKind::ProcessLoopback } else { BackendKind::EndpointLoopback };
        let way = WayIn::new(tx);
        let mut threads = Vec::new();
        let log = DeviceLog::default();

        if streams.system {
            FELL_BACK.store(false, Ordering::SeqCst); // this recording tries process loopback afresh
            let (stop, way, log) = (stop.clone(), way.clone(), log.clone());
            threads.push(spawn_named("el-audio-system", move || capture_loop(Channel::System, process_loopback, &stop, &way, &log)));
        }
        if streams.mic {
            let (stop, way, log) = (stop.clone(), way.clone(), log.clone());
            threads.push(spawn_named("el-audio-mic", move || capture_loop(Channel::Mic, false, &stop, &way, &log)));
        }
        Ok(Self { kind, stop, way, threads, log })
    }
}

impl CaptureBackend for WindowsBackend {
    fn kind(&self) -> BackendKind {
        self.kind.clone()
    }

    fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        // A driver that hangs in its opening never ends its thread: the recording is finished without it.
        ends_within(self.threads.drain(..), CLOSES_WITHIN);
        self.way.close();
    }

    fn take_notices(&mut self) -> Vec<DeviceNotice> {
        self.log.take()
    }
}

impl Drop for WindowsBackend {
    fn drop(&mut self) {
        self.stop();
    }
}

fn spawn_named(name: &str, f: impl FnOnce() + Send + 'static) -> JoinHandle<()> {
    std::thread::Builder::new().name(name.into()).spawn(f).expect("spawn audio thread")
}

/// Opens the stream, captures until `stop`, and transparently reopens after device loss or default-device change
/// (each reopen leaves a gap the timeline fills with silence; `devices.rs` decides the waits and what is said).
fn capture_loop(channel: Channel, process_loopback: bool, stop: &AtomicBool, way: &WayIn, log: &DeviceLog) {
    let _first = SoundFirst::take(channel);
    if initialize_mta().is_err() {
        // Already initialized on this thread is fine; anything else surfaces on the first call below.
    }
    let mut use_process_loopback = process_loopback;
    let mut room = KEPT_HNS;
    let mut reopener = Reopener::new(channel);
    // Windows 10 records their voice from one device: the one the call app plays on (`sound_route`), looked at on a
    // thread of its own so the stream never waits for a look. Without that thread, the default device as before.
    let mut following = (channel == Channel::System && !process_loopback).then(start_following).flatten();
    while !stop.load(Ordering::SeqCst) {
        if let Some(following) = following.as_mut() {
            following.prepare(sound_route::call_app(), sound_route::allowed(), Instant::now());
        }
        let result = run_stream(channel, use_process_loopback, &mut room, following.as_mut(), stop, way, &mut |news: StreamNews| {
            let notice = match news {
                StreamNews::Opened { id, name, followed: Some(kind) } => reopener.followed_to(Instant::now(), id, name, kind),
                StreamNews::Opened { id, name, followed: None } => reopener.opened_on(Instant::now(), id, name),
                StreamNews::Delivering => reopener.delivering(),
            };
            if let Some(notice) = notice {
                log.push(notice);
            }
        });
        match result {
            Ok(()) => break, // stopped normally
            // Its stop is over: what it finds now says nothing about the recording that runs.
            Err(_) if stop.load(Ordering::SeqCst) => break,
            // Moved to the device the call app plays on: opened there at once, no failure and no wait.
            Err(err) if err == FOLLOWING_THE_CALL => continue,
            Err(err) => {
                eprintln!("[echoledger] {channel:?} capture error: {err}; reopening");
                if let Some(following) = following.as_mut() {
                    following.failed(Instant::now());
                }
                if err == NO_AUDIO
                    && let Some(notice) = reopener.stalled(Instant::now())
                {
                    log.push(notice);
                }
                let (wait, notice) = reopener.failed(Instant::now());
                if let Some(notice) = notice {
                    log.push(notice);
                }
                if channel == Channel::System && use_process_loopback && fall_back_to_endpoint(reopener.ever_opened(), reopener.failures()) {
                    use_process_loopback = false; // feature-test fallback to endpoint loopback
                    FELL_BACK.store(true, Ordering::SeqCst);
                    eprintln!("[echoledger] process loopback failed: this recording now has all sound playing on this computer");
                }
                std::thread::sleep(wait);
            }
        }
    }
}

/// The thread that takes the sound goes before other programs' work while this lives. Without it a computer whose
/// processors are all full let it wait for many seconds, and what was said meanwhile was gone (27 December 2026). It needs
/// next to nothing of the processor: it takes what is there and sleeps again.
enum SoundFirst {
    /// Windows' own service for sound ("Pro Audio").
    Service(windows::Win32::Foundation::HANDLE),
    /// That service said no: the thread's own priority.
    Thread,
    /// Both said no: as every other thread.
    No,
}

impl SoundFirst {
    /// For the calling thread, which also has to give it back.
    fn take(channel: Channel) -> Self {
        use windows::Win32::System::Threading::AvSetMmThreadCharacteristicsW;
        let mut task = 0;
        match unsafe { AvSetMmThreadCharacteristicsW(windows::core::w!("Pro Audio"), &mut task) } {
            Ok(given) => Self::Service(given),
            Err(err) => {
                eprintln!("[echoledger] {channel:?}: Windows' service for sound gives no priority: {err}");
                Self::by_thread(channel)
            }
        }
    }

    fn by_thread(channel: Channel) -> Self {
        use windows::Win32::System::Threading::{GetCurrentThread, SetThreadPriority, THREAD_PRIORITY_TIME_CRITICAL};
        match unsafe { SetThreadPriority(GetCurrentThread(), THREAD_PRIORITY_TIME_CRITICAL) } {
            Ok(()) => Self::Thread,
            Err(err) => {
                eprintln!("[echoledger] {channel:?}: the recording's thread has no priority: {err}");
                Self::No
            }
        }
    }
}

impl Drop for SoundFirst {
    fn drop(&mut self) {
        use windows::Win32::System::Threading::{AvRevertMmThreadCharacteristics, GetCurrentThread, SetThreadPriority, THREAD_PRIORITY_NORMAL};
        let _ = match self {
            Self::Service(given) => unsafe { AvRevertMmThreadCharacteristics(*given) },
            Self::Thread => unsafe { SetThreadPriority(GetCurrentThread(), THREAD_PRIORITY_NORMAL) },
            Self::No => Ok(()),
        };
    }
}

/// How much sound Windows keeps for a recording that cannot take it at once: 2 s, in 100 ns. It makes nothing later,
/// because Windows calls for each packet as before.
const KEPT_HNS: i64 = 20_000_000;

/// `open` with the `room` this recording still asks for. When that opens nothing and the smallest buffer does, the room
/// was to blame, and the recording asks for the smallest one from then on. `open` makes a client of its own each time and
/// starts it: one that was refused is not used again. The error is the one of the smallest buffer.
fn with_room<T>(channel: Channel, room: &mut i64, mut open: impl FnMut(i64) -> Result<T, String>) -> Result<T, String> {
    let refused = match open(*room) {
        Err(err) if *room > 0 => err,
        answer => return answer,
    };
    let opened = open(0)?;
    *room = 0;
    eprintln!("[echoledger] {channel:?}: Windows keeps only its smallest buffer: {refused}");
    Ok(opened)
}

/// A stream with room that ended before its first packet: whether the next one asks for the smallest buffer. Quiet alone
/// is no sign for the computer's sound, which sends nothing while nothing plays; a microphone always sends. A device that
/// is gone says nothing about the room either.
fn room_to_blame(channel: Channel, taken: bool, ended: &Ended) -> bool {
    !taken
        && match ended {
            Ended::Refused => true,
            Ended::Quiet => channel == Channel::Mic,
            Ended::Otherwise => false,
        }
}

/// How a stream ended, as far as its room is concerned.
#[derive(Clone, Copy, Debug)]
enum Ended {
    /// Windows gave an error for a packet, though the device is there.
    Refused,
    /// No packet for a long time.
    Quiet,
    Otherwise,
}

/// What a stream tells `capture_loop` while it runs.
enum StreamNews {
    /// It runs, on this device when it has one of its own; `followed` (with what the device is, for the log) when a look
    /// moved it there from a running stream (Windows 10).
    Opened { id: Option<String>, name: Option<String>, followed: Option<DeviceKind> },
    /// Its first packet arrived.
    Delivering,
}

/// The error of a microphone stream that stayed open and delivered nothing.
const NO_AUDIO: &str = "no audio from the microphone";

/// How a Windows 10 stream of their voice ends to open again at once on the device the call app plays on: no failure.
const FOLLOWING_THE_CALL: &str = "the call plays on another device";

/// One stream until `stop` (`Ok`) or until its device goes or should change (`Err`). `news` is told once it runs and when
/// its first packet arrives. `following` (Windows 10's their voice) says which device it opens on, and its looks may
/// move it.
fn run_stream(channel: Channel, process_loopback: bool, room: &mut i64, mut following: Option<&mut Following<WasapiRoutes>>, stop: &AtomicBool, way: &WayIn, news: &mut dyn FnMut(StreamNews)) -> Result<(), String> {
    let format = WaveFormat::new(32, 32, &SampleType::Float, TARGET_RATE as usize, 1, None);
    let enumerator = DeviceEnumerator::new().map_err(|e| e.to_string())?;
    let mut follow_default = true;
    let mut followed: Option<DeviceKind> = None;

    // No device: all the computer's sound but our own.
    let (device, device_id, device_name): (Option<wasapi::Device>, Option<String>, Option<String>) = match channel {
        Channel::System if process_loopback => (None, None, None),
        Channel::System => {
            // Windows 10: the device the call app plays on (`sound_route`); else the default one, followed when it
            // changes, as always.
            let call_device = following.as_deref().and_then(Following::call_device).map(str::to_string);
            let device = match &call_device {
                Some(id) => enumerator.get_device(id).map_err(|e| e.to_string())?,
                None => enumerator.get_default_device(&Direction::Render).map_err(|e| e.to_string())?,
            };
            follow_default = call_device.is_none();
            let id = device.get_id().ok().or(call_device);
            let mut name = device.get_friendlyname().ok();
            // Moved here by a look: the line says its name as people know it, the log what it is.
            if following.as_deref().is_some_and(Following::moving) {
                name = name.map(|n| sound_route::friendly(&n));
                followed = Some(DeviceKind { form_factor: form_factor(&device), bus: sound_route::bus_of(instance_id(&device).as_deref()) });
            }
            (Some(device), id, name)
        }
        Channel::Mic => {
            // The chosen microphone while it is connected, else the default communications device.
            let chosen = super::choose_mic(&input_devices_with(&enumerator), super::preferred_mic().as_deref());
            if let Some(device) = chosen.and_then(|id| enumerator.get_device(&id).ok()) {
                follow_default = false;
                let id = device.get_id().ok();
                let name = device.get_friendlyname().ok();
                (Some(device), id, name)
            } else {
                let device = enumerator.get_default_device_for_role(&Direction::Capture, &Role::Communications).map_err(|e| e.to_string())?;
                let id = device.get_id().ok();
                let name = device.get_friendlyname().ok();
                (Some(device), id, name)
            }
        }
    };

    let (client, event, capture) = with_room(channel, room, |buffer_duration_hns| {
        let mut client = match &device {
            Some(device) => device.get_iaudioclient(),
            // `false` = PROCESS_LOOPBACK_MODE_EXCLUDE_TARGET_PROCESS_TREE: everything except EchoLedger itself.
            None => AudioClient::new_application_loopback_client(std::process::id(), false),
        }
        .map_err(|e| e.to_string())?;
        client.initialize_client(&format, &Direction::Capture, &StreamMode::EventsShared { autoconvert: true, buffer_duration_hns }).map_err(|e| e.to_string())?;
        let event = client.set_get_eventhandle().map_err(|e| e.to_string())?;
        let capture = client.get_audiocaptureclient().map_err(|e| e.to_string())?;
        client.start_stream().map_err(|e| e.to_string())?;
        Ok((client, event, capture))
    })?;
    news(StreamNews::Opened { id: device_id.clone(), name: device_name, followed });
    if let (Some(following), Some(id)) = (following.as_deref_mut(), device_id.as_ref()) {
        following.opened(id.clone());
    }

    // Follow device changes (headset unplug / Bluetooth switch, a chosen microphone going or coming back) for endpoint
    // streams, beside this thread.
    let the_default = Arc::new(AtomicBool::new(follow_default));
    let look = device_id.and_then(|id| {
        let the_default = the_default.clone();
        DeviceLook::start(LOOK_AT_DEVICES, move || {
            let _ = initialize_mta();
            let enumerator = DeviceEnumerator::new().ok();
            move || enumerator.as_ref().map_or(Ok(()), |enumerator| still_right(enumerator, channel, &id, &the_default))
        })
        .inspect_err(|err| eprintln!("[echoledger] {channel:?}: nobody looks whether the device changes: {err}"))
        .ok()
    });

    let mut taken = Taken { last: Instant::now(), any: false };
    let mut ended = Ended::Otherwise;
    let result = (|| -> Result<(), String> {
        while !stop.load(Ordering::SeqCst) {
            // Windows 10's their voice: each look as it comes (taken on their own thread, so this never waits for one).
            match following.as_deref_mut().and_then(|following| following.poll(Instant::now())) {
                Some(Step::Move(_)) => return Err(FOLLOWING_THE_CALL.into()),
                // The same device by another answer: only whether a change of the default moves it changes.
                Some(Step::Keep(listen)) => the_default.store(listen == Listen::Default, Ordering::SeqCst),
                None => {}
            }
            if let Some(why) = look.as_ref().and_then(DeviceLook::moved) {
                return Err(why);
            }
            // After a time-out too: a thread that got no processor for long finds the packets that waited for it. A device
            // that was removed calls no more either, and asking for the next packet is what reports it.
            let called = event.wait_for_event(200).is_ok();
            let had = taken.last;
            match take_packets(channel, &capture, &mut taken, way, news, &|| stop.load(Ordering::SeqCst)) {
                Ok(true) => {}
                Ok(false) => return Ok(()), // recorder gone
                Err(err) => {
                    if !device_gone(&err) {
                        ended = Ended::Refused;
                    }
                    return Err(err.to_string());
                }
            }
            // No packets (silence on endpoint loopback): the timeline fills the gap. A microphone delivers packets even in
            // silence, so none for a while means it died quietly. A new stream has longer for its first one, so a device
            // that is slow to wake is not torn down.
            if !called && taken.last == had && channel == Channel::Mic && taken.last.elapsed() >= packet_limit(taken.any) {
                ended = Ended::Quiet;
                return Err(NO_AUDIO.into());
            }
        }
        Ok(())
    })();
    if *room > 0 && result.is_err() && room_to_blame(channel, taken.any, &ended) {
        *room = 0;
        eprintln!("[echoledger] {channel:?}: no sound with two seconds of room, the next stream has Windows' smallest buffer");
    }
    // What still waits belongs to the recording, however the stream ended. A moment is enough for all of it.
    let until = Instant::now() + LAST_PACKETS_WITHIN;
    let _ = take_packets(channel, &capture, &mut taken, way, news, &|| Instant::now() >= until);
    let _ = client.stop_stream();
    result
}

/// How long a stream that ends may still hand over what Windows kept: 2 s of sound are copied in a few milliseconds.
const LAST_PACKETS_WITHIN: Duration = Duration::from_millis(250);

/// The packets a stream has handed over.
struct Taken {
    last: Instant,
    any: bool,
}

/// Hands over every packet that waits, until there is none or `enough`. False: nobody takes them any more.
fn take_packets(channel: Channel, capture: &wasapi::AudioCaptureClient, taken: &mut Taken, way: &WayIn, news: &mut dyn FnMut(StreamNews), enough: &dyn Fn() -> bool) -> Result<bool, wasapi::WasapiError> {
    while !enough() {
        let Some((samples, info)) = next_packet(capture)? else { break };
        taken.last = Instant::now();
        if !taken.any {
            taken.any = true;
            news(StreamNews::Delivering);
        }
        let ts_ns = if info.flags.timestamp_error { None } else { Some(info.timestamp.saturating_mul(100)) };
        if !way.send(AudioChunk { channel, samples, ts_ns, discontinuity: info.flags.data_discontinuity }) {
            return Ok(false);
        }
    }
    Ok(true)
}

/// The packet that waits next, as mono samples; none when none waits. wasapi has a second way to read one, into a queue,
/// and that one ends the app when the device is pulled out while it reads (0.26: an `unwrap` on ReleaseBuffer, which may
/// answer that the device is gone). This way the answer comes back as an error, and the stream opens again.
fn next_packet(capture: &wasapi::AudioCaptureClient) -> Result<Option<(Vec<f32>, wasapi::BufferInfo)>, wasapi::WasapiError> {
    let frames = capture.get_next_packet_size()?.unwrap_or(0) as usize;
    if frames == 0 {
        return Ok(None);
    }
    // Windows gives the size it said. Were it ever more, there is place for 100 ms, because a packet that does not fit is lost.
    let mut bytes = vec![0; frames.max(TARGET_RATE as usize / 10) * 4];
    let (read, info) = capture.read_from_device(&mut bytes)?;
    let mut samples: Vec<f32> = bytes.as_chunks::<4>().0[..read as usize].iter().map(|b| f32::from_le_bytes(*b)).collect();
    if info.flags.silent {
        samples.fill(0.0); // wasapi does not zero-fill SILENT packets
    }
    Ok(Some((samples, info)))
}

/// Whether Windows says that the stream's device was pulled out, switched off or changed.
fn device_gone(err: &wasapi::WasapiError) -> bool {
    matches!(err, wasapi::WasapiError::Windows(err) if err.code() == windows::Win32::Media::Audio::AUDCLNT_E_DEVICE_INVALIDATED)
}

/// How often a stream's device is looked at.
const LOOK_AT_DEVICES: Duration = Duration::from_secs(1);

/// Whether a stream on the device `id` still records the right one (`Err`: why not). Each question here waits for
/// Windows' own sound service, so never on the thread that takes the sound.
fn still_right(enumerator: &DeviceEnumerator, channel: Channel, id: &str, the_default: &AtomicBool) -> Result<(), String> {
    let follow_default = the_default.load(Ordering::SeqCst);
    if channel == Channel::Mic {
        let chosen = super::preferred_mic().and_then(|preferred| super::choose_mic(&input_devices_with(enumerator), Some(&preferred)));
        match chosen {
            Some(chosen) if chosen != id => return Err("the chosen microphone changed".into()),
            None if !follow_default => return Err("the chosen microphone is gone".into()),
            _ => {}
        }
    }
    if follow_default {
        let current = match channel {
            Channel::Mic => enumerator.get_default_device_for_role(&Direction::Capture, &Role::Communications),
            Channel::System => enumerator.get_default_device(&Direction::Render),
        };
        if let Ok(device) = current
            && device.get_id().ok().as_deref() != Some(id)
        {
            return Err("default device changed".into());
        }
    }
    Ok(())
}

/// The active capture endpoints with their friendly names; the default communications device is marked, and
/// Bluetooth ones are told by their device instance id or their name (`is_bluetooth_mic`).
fn input_devices_with(enumerator: &DeviceEnumerator) -> Vec<super::InputDevice> {
    let default = enumerator.get_default_device_for_role(&Direction::Capture, &Role::Communications).ok().and_then(|d| d.get_id().ok());
    let Ok(collection) = enumerator.get_device_collection(&Direction::Capture) else { return Vec::new() };
    (&collection)
        .into_iter()
        .filter_map(Result::ok)
        .filter_map(|device| {
            let id = device.get_id().ok()?;
            let name = device.get_friendlyname().unwrap_or_else(|_| "Microphone".into());
            let bluetooth = super::is_bluetooth_mic(super::bus_of_instance_id(instance_id(&device).as_deref()), &name);
            Some(super::InputDevice { is_default: default.as_deref() == Some(id.as_str()), id, name, bluetooth })
        })
        .collect()
}

/// The device instance id of the hardware behind an endpoint ("{1}.BTHHFENUM\BthHFPAudio\8&…" for a Bluetooth
/// headset), from the endpoint's property store ({b3f8fa53-0004-438e-9003-51a46e139bfc},2); none when it cannot be read.
fn instance_id(device: &wasapi::Device) -> Option<String> {
    use windows::Win32::Foundation::PROPERTYKEY;
    use windows::Win32::System::Com::StructuredStorage::{PropVariantClear, PropVariantToStringAlloc};
    use windows::Win32::System::Com::{CoTaskMemFree, STGM_READ};
    const KEY: PROPERTYKEY = PROPERTYKEY { fmtid: windows::core::GUID::from_u128(0xb3f8fa53_0004_438e_9003_51a46e139bfc), pid: 2 };
    // The store and the value are released here: PropVariantClear for the value, CoTaskMemFree for the copied text.
    let store = unsafe { device.as_immdevice().OpenPropertyStore(STGM_READ) }.ok()?;
    let mut value = unsafe { store.GetValue(&KEY) }.ok()?;
    let text = unsafe { PropVariantToStringAlloc(&value) };
    let _ = unsafe { PropVariantClear(&mut value) };
    let text = text.ok()?;
    let id = unsafe { text.to_string() }.ok();
    unsafe { CoTaskMemFree(Some(text.0.cast())) };
    id.filter(|id| !id.is_empty())
}

/// The system's default output device (V23-25's headphones; a call app's own speaker choice can differ): its name, what
/// it is from its form factor, and Bluetooth from its bus or name.
pub fn output_device() -> Option<super::OutputDevice> {
    let _ = initialize_mta();
    let enumerator = DeviceEnumerator::new().ok()?;
    let device = enumerator.get_default_device_for_role(&Direction::Render, &Role::Console).ok()?;
    let name = device.get_friendlyname().ok()?;
    let bluetooth = super::is_bluetooth_mic(super::bus_of_instance_id(instance_id(&device).as_deref()), &name);
    Some(super::OutputDevice { name, bluetooth, form: super::form_of_endpoint(form_factor(&device)) })
}

/// An endpoint's form factor (`PKEY_AudioEndpoint_FormFactor`, an `EndpointFormFactor`: headphones, a headset,
/// speakers…) from its property store; none when it cannot be read.
fn form_factor(device: &wasapi::Device) -> Option<u32> {
    use windows::Win32::Media::Audio::PKEY_AudioEndpoint_FormFactor;
    use windows::Win32::System::Com::STGM_READ;
    use windows::Win32::System::Com::StructuredStorage::{PropVariantClear, PropVariantToUInt32};
    // The store and the value are released here: PropVariantClear for the value.
    let store = unsafe { device.as_immdevice().OpenPropertyStore(STGM_READ) }.ok()?;
    let mut value = unsafe { store.GetValue(&PKEY_AudioEndpoint_FormFactor) }.ok()?;
    let form = unsafe { PropVariantToUInt32(&value) };
    let _ = unsafe { PropVariantClear(&mut value) };
    form.ok()
}

/// The connected microphones (`input_devices` command).
pub fn input_devices() -> Vec<super::InputDevice> {
    let _ = initialize_mta();
    DeviceEnumerator::new().map(|e| input_devices_with(&e)).unwrap_or_default()
}

/// How many samples a second the capture endpoint sends (`PKEY_AudioEngine_DeviceFormat` of its property store, so nothing
/// is opened).
pub fn mic_rate(id: &str) -> Option<u32> {
    let _ = initialize_mta();
    let format = DeviceEnumerator::new().ok()?.get_device(id).ok()?.get_device_format().ok()?;
    Some(format.get_samplespersec())
}

/// Pids with an Active audio session on any active endpoint of `direction` (EchoLedger and the idle process
/// excluded). Sessions come from `IAudioSessionManager2::GetSessionEnumerator` / `IAudioSessionEnumerator`, the pid
/// from `IAudioSessionControl2::GetProcessId` (wasapi-0.26.0 `src/api.rs`: `get_device_collection` line 375,
/// `get_iaudiosessionmanager` 601, `get_audiosessionenumerator`/`get_count`/`get_session` 1690-1712,
/// `get_state`/`get_process_id` 1813-1851).
pub fn active_session_pids(direction: Direction) -> Vec<u32> {
    let mut out = Vec::new();
    let _ = initialize_mta();
    let Ok(enumerator) = DeviceEnumerator::new() else { return out };
    let Ok(collection) = enumerator.get_device_collection(&direction) else { return out };
    let own = std::process::id();
    let count = collection.get_nbr_devices().unwrap_or(0);
    for i in 0..count {
        let Ok(device) = collection.get_device_at_index(i) else { continue };
        let Ok(manager) = device.get_iaudiosessionmanager() else { continue };
        let Ok(sessions) = manager.get_audiosessionenumerator() else { continue };
        let n = sessions.get_count().unwrap_or(0);
        for s in 0..n {
            let Ok(control) = sessions.get_session(s) else { continue };
            if !matches!(control.get_state(), Ok(wasapi::SessionState::Active)) {
                continue;
            }
            let Ok(pid) = control.get_process_id() else { continue };
            if pid != 0 && pid != own && !out.contains(&pid) {
                out.push(pid);
            }
        }
    }
    out
}

/// Active capture sessions on every capture endpoint: (pid, image file name, package family name).
pub fn active_capture_processes() -> Vec<(u32, String, Option<String>)> {
    active_session_pids(Direction::Capture)
        .into_iter()
        .map(|pid| {
            let (image, pfn) = process_identity(pid);
            (pid, image, pfn)
        })
        .collect()
}

/// Apps playing sound now (Live Translate, v1.3): (pid, image file name) of every active render session.
pub fn active_playback_processes() -> Vec<(u32, String)> {
    active_session_pids(Direction::Render).into_iter().map(|pid| (pid, process_identity(pid).0)).filter(|(_, image)| !image.is_empty()).collect()
}

/// What WASAPI says about where sound plays ([`sound_route::SoundRoutes`]): the active render endpoints
/// (`IMMDeviceEnumerator::EnumAudioEndpoints`) by their friendly names, the sessions on each (`IAudioSessionManager2`,
/// `IAudioSessionControl2::GetProcessId` and `GetState`, an active session's `IAudioMeterInformation` peak), the two
/// default render endpoints, and the process tree. Nothing when the system can't be asked (no audio service).
pub struct WasapiRoutes {
    enumerator: Option<DeviceEnumerator>,
}

impl WasapiRoutes {
    pub fn new() -> Self {
        let _ = initialize_mta();
        Self { enumerator: DeviceEnumerator::new().ok() }
    }

    /// Wakes the follow's looks (`wake`) when a device comes, goes, changes state or becomes the default
    /// (`IMMNotificationClient`, until the registration is dropped); none when the system can't tell. The log says what
    /// happened to a speaker or headset, never which one. The callbacks run on a system thread and only send.
    fn watch(&self, wake: &SyncSender<()>) -> Option<wasapi::DeviceEventRegistration> {
        let enumerator = self.enumerator.as_ref()?;
        let mut callbacks = wasapi::DeviceEventCallbacks::new();
        let woken = wake.clone();
        callbacks.set_device_state_callback(move |id, state| {
            if plays_sound(&id) {
                eprintln!("[echoledger] a sound device's state is {state} now; looking where the call plays");
            }
            let _ = woken.try_send(());
        });
        let woken = wake.clone();
        callbacks.set_device_added_callback(move |id| {
            if plays_sound(&id) {
                eprintln!("[echoledger] a sound device was added; looking where the call plays");
            }
            let _ = woken.try_send(());
        });
        let woken = wake.clone();
        callbacks.set_device_removed_callback(move |id| {
            if plays_sound(&id) {
                eprintln!("[echoledger] a sound device was removed; looking where the call plays");
            }
            let _ = woken.try_send(());
        });
        let woken = wake.clone();
        callbacks.set_default_device_callback(move |direction, role, _| {
            if direction == Direction::Render {
                eprintln!("[echoledger] the default sound device ({role:?}) changed; looking where the call plays");
                let _ = woken.try_send(());
            }
        });
        enumerator.register_notification_callback(callbacks).ok()
    }
}

impl Default for WasapiRoutes {
    fn default() -> Self {
        Self::new()
    }
}

/// Whether an endpoint id is a render endpoint's (`{0.0.0.00000000}.{…}`; a capture endpoint's is `{0.0.1.…}`).
fn plays_sound(id: &str) -> bool {
    id.starts_with("{0.0.0.")
}

impl SoundRoutes for WasapiRoutes {
    fn devices(&mut self) -> Vec<PlayDevice> {
        let Some(enumerator) = self.enumerator.as_ref() else { return Vec::new() };
        let Ok(collection) = enumerator.get_device_collection(&Direction::Render) else { return Vec::new() };
        let own = std::process::id();
        (&collection)
            .into_iter()
            .filter_map(Result::ok)
            .filter_map(|device| {
                let id = device.get_id().ok()?;
                let name = sound_route::friendly(&device.get_friendlyname().unwrap_or_default());
                Some(PlayDevice { id, name, sessions: sessions_on(&device, own) })
            })
            .collect()
    }

    fn defaults(&mut self) -> Defaults {
        let Some(enumerator) = self.enumerator.as_ref() else { return Defaults::default() };
        let id = |role: &Role| enumerator.get_default_device_for_role(&Direction::Render, role).ok().and_then(|d| d.get_id().ok());
        Defaults { communications: id(&Role::Communications), console: id(&Role::Console) }
    }

    fn parents(&mut self) -> HashMap<u32, u32> {
        parent_map()
    }

    fn created(&mut self, pid: u32) -> Option<u64> {
        process_started(pid)
    }
}

/// When a process started (`GetProcessTimes`: 100 ns since 1601), none when it can't be opened (it ended, or it is
/// protected).
fn process_started(pid: u32) -> Option<u64> {
    use windows::Win32::Foundation::{CloseHandle, FILETIME};
    use windows::Win32::System::Threading::{GetProcessTimes, OpenProcess, PROCESS_QUERY_LIMITED_INFORMATION};

    let handle = unsafe { OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, false, pid) }.ok()?;
    let (mut created, mut exited, mut kernel, mut user) = (FILETIME::default(), FILETIME::default(), FILETIME::default(), FILETIME::default());
    let read = unsafe { GetProcessTimes(handle, &mut created, &mut exited, &mut kernel, &mut user) }.is_ok();
    let _ = unsafe { CloseHandle(handle) };
    read.then(|| (u64::from(created.dwHighDateTime) << 32) | u64::from(created.dwLowDateTime))
}

/// The sessions on one render endpoint: each one's process, whether it is active, and an active one's peak (0 to 1).
/// EchoLedger's own and the system sounds' (pid 0) are left out.
fn sessions_on(device: &wasapi::Device, own: u32) -> Vec<Session> {
    let Ok(manager) = device.get_iaudiosessionmanager() else { return Vec::new() };
    let Ok(sessions) = manager.get_audiosessionenumerator() else { return Vec::new() };
    (0..sessions.get_count().unwrap_or(0))
        .filter_map(|i| sessions.get_session(i).ok())
        .filter_map(|control| {
            let pid = control.get_process_id().ok().filter(|pid| *pid != 0 && *pid != own)?;
            let active = matches!(control.get_state(), Ok(wasapi::SessionState::Active));
            let peak = if active { control.get_audiometerinformation().and_then(|meter| meter.get_peak_value()).unwrap_or(0.0) } else { 0.0 };
            Some(Session { pid, active, peak })
        })
        .collect()
}

/// Notices that come together (a headset: added, its state, three default roles) make one look once they settle.
const SETTLE: Duration = Duration::from_millis(300);

/// Windows 10's follow for one recording's system channel ([`sound_route::Following`]): WASAPI for the look each stream
/// opens with, and a thread of its own (`el-audio-follow`) that looks where the call plays every 2 s and soon after a
/// device comes, goes or becomes the default. None when the system won't start that thread: their voice is then recorded
/// from the default device, as before, and the capture thread goes on.
fn start_following() -> Option<Following<WasapiRoutes>> {
    Following::start(WasapiRoutes::new(), |looker| std::thread::Builder::new().name("el-audio-follow".into()).spawn(move || look_loop(looker)))
}

/// The follow's looks: one every [`sound_route::LOOK_EVERY`] and one soon after the system says a device changed, each
/// handed to the capture thread (`give`), until `stop`.
fn look_loop(looker: Looker) {
    let Looker { stop, wake, woken, give } = looker;
    let _ = initialize_mta();
    let mut routes = WasapiRoutes::new();
    let _watching = routes.watch(&wake);
    let mut next = Instant::now() + sound_route::LOOK_EVERY;
    while !stop.load(Ordering::SeqCst) {
        if woken.recv_timeout(next.saturating_duration_since(Instant::now())).is_ok() {
            let settled = Instant::now() + SETTLE;
            while !stop.load(Ordering::SeqCst) && woken.recv_timeout(settled.saturating_duration_since(Instant::now())).is_ok() {}
        }
        if stop.load(Ordering::SeqCst) {
            break;
        }
        let look = sound_route::look(&mut routes, sound_route::call_app(), sound_route::allowed());
        // Full only while the capture thread opens a stream, which takes a look of its own then.
        let _ = give.try_send(look);
        next = Instant::now() + sound_route::LOOK_EVERY;
    }
}

/// The package check's sound (package_check.rs: CI's MSIX job, with a virtual sound card that plays a tone): each way
/// EchoLedger records sound on Windows, for `listen`, as its level (RMS, none when nothing came): `tone_pid`'s sound alone
/// (Windows 11's per-app loopback, as Live Translate hears one app), all the computer's sound (Windows 10's endpoint
/// loopback), the system sound a recording takes on this build (its own loopback), and the microphone. The same
/// streams a recording opens, in this process, so a package's limits show.
pub fn sound_check(tone_pid: Option<u32>, listen: Duration) -> Vec<(&'static str, Result<f32, String>)> {
    fn level(samples: &[f32]) -> Result<f32, String> {
        if samples.is_empty() {
            return Err("no sound came".into());
        }
        Ok((samples.iter().map(|s| s * s).sum::<f32>() / samples.len() as f32).sqrt())
    }
    let stop_after = |stop: &AtomicBool| {
        std::thread::sleep(listen);
        stop.store(true, Ordering::SeqCst);
    };
    let stream = |channel: Channel, process_loopback: bool| -> Result<f32, String> {
        let stop = AtomicBool::new(false);
        let (tx, rx) = std::sync::mpsc::channel();
        let way = WayIn::new(tx);
        let log = DeviceLog::default();
        std::thread::scope(|scope| {
            scope.spawn(|| stop_after(&stop));
            capture_loop(channel, process_loopback, &stop, &way, &log);
        });
        let samples: Vec<f32> = rx.try_iter().filter(|chunk: &AudioChunk| chunk.channel == channel).flat_map(|chunk| chunk.samples).collect();
        level(&samples).map_err(|e| format!("{e} ({:?})", log.take()))
    };
    // Each named before it opens, so a stream that takes the process down is the last one named.
    let named = |name: &str| eprintln!("[echoledger] package check: checking {name}");
    named("one app's sound");
    let one_app = match tone_pid {
        None => Err("no tone player was named".into()),
        Some(pid) => {
            let stop = AtomicBool::new(false);
            let mut samples = Vec::new();
            let heard = std::thread::scope(|scope| {
                scope.spawn(|| stop_after(&stop));
                app_loopback(pid, &stop, |more| samples.extend(more))
            });
            heard.and_then(|()| level(&samples))
        }
    };
    let own = os_build().is_some_and(supports_process_loopback);
    let mut rows = vec![("one app's sound (Windows 11 per-app)", one_app)];
    named("all sound");
    rows.push(("all sound (Windows 10)", stream(Channel::System, false)));
    named("a recording's system sound");
    let recording = if own { "a recording's system sound (per-app, all but EchoLedger)" } else { "a recording's system sound (all sound)" };
    rows.push((recording, stream(Channel::System, own)));
    named("microphone");
    // What Windows' privacy switches say, for a microphone that gives nothing (its stream is refused while one is off).
    let consent = |e: String| format!("{e}; microphone consent: {}", crate::audio::health::microphone_permission());
    rows.push(("microphone", stream(Channel::Mic, false).map_err(consent)));
    rows
}

/// One app's sound for Live Translate (v1.3): process loopback that INCLUDES `pid` and its child processes (a
/// browser with all its tabs), 16 kHz mono f32 (WASAPI converts), handed to `on_samples` until `stop` is set. Needs
/// Windows build 20348 or later; no injection into the app, only the audio engine's own copy of its sound.
pub fn app_loopback(pid: u32, stop: &AtomicBool, mut on_samples: impl FnMut(Vec<f32>)) -> Result<(), String> {
    if !os_build().is_some_and(supports_process_loopback) {
        return Err("Live Translate needs Windows 10 21H2 (build 20348) or later to hear one app.".into());
    }
    let _ = initialize_mta();
    let format = WaveFormat::new(32, 32, &SampleType::Float, 16_000, 1, None);
    let mode = StreamMode::EventsShared { autoconvert: true, buffer_duration_hns: 0 };
    // `true` = PROCESS_LOOPBACK_MODE_INCLUDE_TARGET_PROCESS_TREE: only this app (and its children).
    let mut client = AudioClient::new_application_loopback_client(pid, true).map_err(|e| e.to_string())?;
    client.initialize_client(&format, &Direction::Capture, &mode).map_err(|e| e.to_string())?;
    let event = client.set_get_eventhandle().map_err(|e| e.to_string())?;
    let capture = client.get_audiocaptureclient().map_err(|e| e.to_string())?;
    client.start_stream().map_err(|e| e.to_string())?;
    let result = (|| -> Result<(), String> {
        while !stop.load(Ordering::SeqCst) {
            if event.wait_for_event(200).is_err() {
                continue;
            }
            while let Some((samples, _)) = next_packet(&capture).map_err(|e| e.to_string())? {
                on_samples(samples);
            }
        }
        Ok(())
    })();
    let _ = client.stop_stream();
    result
}

/// Is `identity` a call app or a browser (the processes a tree is anchored on)?
fn recognised(identity: &(String, Option<String>)) -> bool {
    crate::detect::classify::classify_windows(&identity.0, identity.1.as_deref()).is_some() || crate::detect::classify::is_browser_image(&identity.0)
}

/// From `pid`, climbs while the parent has the same image name (case-insensitive) and returns the top-most one.
fn top_same_name(pid: u32, image: &str, parents: &HashMap<u32, u32>, identity: &impl Fn(u32) -> (String, Option<String>)) -> u32 {
    let mut top = pid;
    if image.is_empty() {
        return top;
    }
    for _ in 0..MAX_ANCESTORS {
        let Some(&parent) = parents.get(&top) else { break };
        if parent == 0 || parent == top || parent == pid {
            break; // root, self-parented or a cycle
        }
        if !identity(parent).0.eq_ignore_ascii_case(image) {
            break;
        }
        top = parent;
    }
    top
}

/// How far the parent walks go (helpers sit 1-4 levels below the app; the bound keeps stale tables cheap).
const MAX_ANCESTORS: usize = 8;

/// The root of the application tree `pid` belongs to. Anchor: the process itself if it is a call app or a browser,
/// else the nearest of up to 8 ancestors that is; the root is then the top-most same-name ancestor of the anchor
/// (a Chrome utility process → the Chrome browser process; WebView2 → WhatsApp). Without an anchor: the top-most
/// same-name ancestor of `pid` (multi-process apps), else `pid`. `identity` maps a pid to (image file name, package
/// family name) and is injectable for tests.
pub fn resolve_root_with(pid: u32, parents: &HashMap<u32, u32>, identity: impl Fn(u32) -> (String, Option<String>)) -> u32 {
    let own = identity(pid);
    let mut anchor = recognised(&own).then_some((pid, own.0.clone()));
    if anchor.is_none() {
        let mut current = pid;
        for _ in 0..MAX_ANCESTORS {
            let Some(&parent) = parents.get(&current) else { break };
            if parent == 0 || parent == current || parent == pid {
                break;
            }
            let who = identity(parent);
            if recognised(&who) {
                anchor = Some((parent, who.0));
                break;
            }
            current = parent;
        }
    }
    match anchor {
        Some((at, image)) => top_same_name(at, &image, parents, &identity),
        None => top_same_name(pid, &own.0, parents, &identity),
    }
}

/// The application trees that hold a microphone, each with whether it also plays audio and, for the roots
/// `need_titles` accepts (browsers), its visible window titles. Does nothing beyond the capture enumeration when no
/// other process holds a microphone.
pub fn observe_trees(need_titles: impl Fn(&str) -> bool) -> Vec<crate::detect::decide::TreeAudio> {
    use crate::detect::decide::TreeAudio;

    let capture = active_session_pids(Direction::Capture);
    if capture.is_empty() {
        return Vec::new();
    }
    let render = active_session_pids(Direction::Render);
    let parents = parent_map();
    let own = std::process::id();
    let cache: std::cell::RefCell<HashMap<u32, (String, Option<String>)>> = Default::default();
    let identity = |pid: u32| cache.borrow_mut().entry(pid).or_insert_with(|| process_identity(pid)).clone();

    let mut trees: Vec<TreeAudio> = Vec::new();
    for pid in capture {
        if descends_from(pid, own, &parents) {
            continue;
        }
        let root = resolve_root_with(pid, &parents, identity);
        if trees.iter().any(|t| t.root_pid == root) {
            continue;
        }
        let (image, pfn) = identity(root);
        if crate::detect::own::is_own_program(&image) {
            continue;
        }
        let name = if image.is_empty() { "a protected process".to_string() } else { image };
        trees.push(TreeAudio { root_pid: root, name, pfn, capture_active: true, render_active: false, titles: Vec::new(), urls: Vec::new(), test_page: false });
    }
    for pid in render {
        if descends_from(pid, own, &parents) {
            continue;
        }
        let root = resolve_root_with(pid, &parents, identity);
        if let Some(tree) = trees.iter_mut().find(|t| t.root_pid == root) {
            tree.render_active = true;
        }
    }
    let wanted: Vec<u32> = trees.iter().filter(|t| need_titles(&t.name)).map(|t| t.root_pid).collect();
    if !wanted.is_empty() {
        let mut found: Vec<(u32, isize, u32, String)> = Vec::new();
        for (pid, hwnd, title) in visible_window_titles() {
            // Cheap filter first (the parent walk), then the exact root (a Zoom window launched by Chrome is Zoom's).
            if !wanted.iter().any(|root| descends_from(pid, *root, &parents)) {
                continue;
            }
            let root = resolve_root_with(pid, &parents, identity);
            if wanted.contains(&root) {
                found.push((root, hwnd, pid, title));
            }
        }
        // Chrome's and Brave's private windows say so only in their accessible name: the titles of every Chromium
        // browser's private windows, and of those whose name isn't known, get the marker (fail closed).
        let by_name = |root: u32| trees.iter().any(|t| t.root_pid == root && crate::detect::names::private_told_by_name(&t.name));
        let private = private_windows(found.iter().filter(|f| by_name(f.0)).map(|(_, hwnd, pid, title)| (*hwnd, *pid, title.clone())).collect());
        for (root, hwnd, _, title) in found {
            let title = crate::detect::names::judged_title(title, private.contains(&hwnd));
            if let Some(tree) = trees.iter_mut().find(|t| t.root_pid == root)
                && !tree.titles.contains(&title)
            {
                tree.titles.push(title);
            }
        }
    }
    trees.sort_by_key(|t| t.root_pid);
    trees
}

/// (owning pid, window handle, title) of every visible top-level window of another process with a non-empty title. `EnumWindows`,
/// `IsWindowVisible`, `GetWindowThreadProcessId`, `InternalGetWindowText` (windows-0.62.2
/// `Win32/UI/WindowsAndMessaging/mod.rs`). One UTF-16 buffer is reused.
///
/// Never sends a window message: `GetWindowTextW` sends WM_GETTEXT to windows of this process and waits for the UI
/// thread, so reading titles from the auto-mode thread during a call (since v1.2, for caller names) could freeze the
/// app. EchoLedger's own windows are skipped and `InternalGetWindowText` reads the stored caption.
pub(crate) fn visible_window_titles() -> Vec<(u32, isize, String)> {
    use windows::Win32::Foundation::{HWND, LPARAM};
    use windows::Win32::UI::WindowsAndMessaging::{EnumWindows, GetWindowThreadProcessId, InternalGetWindowText, IsWindowVisible};
    use windows::core::BOOL;

    struct Collect {
        own: u32,
        buf: Vec<u16>,
        out: Vec<(u32, isize, String)>,
    }

    unsafe extern "system" fn each(hwnd: HWND, lparam: LPARAM) -> BOOL {
        // SAFETY: `lparam` is the `&mut Collect` passed to EnumWindows below, alive for the whole enumeration.
        let ctx = unsafe { &mut *(lparam.0 as *mut Collect) };
        if !unsafe { IsWindowVisible(hwnd) }.as_bool() {
            return BOOL::from(true);
        }
        let mut pid = 0u32;
        unsafe { GetWindowThreadProcessId(hwnd, Some(&mut pid)) };
        if pid == 0 || pid == ctx.own {
            return BOOL::from(true);
        }
        let copied = unsafe { InternalGetWindowText(hwnd, &mut ctx.buf) };
        if copied <= 0 {
            return BOOL::from(true);
        }
        let title = String::from_utf16_lossy(&ctx.buf[..copied as usize]);
        if !title.trim().is_empty() {
            ctx.out.push((pid, hwnd.0 as isize, title));
        }
        BOOL::from(true)
    }

    let mut ctx = Collect { own: std::process::id(), buf: vec![0u16; 512], out: Vec::new() };
    let _ = unsafe { EnumWindows(Some(each), LPARAM(&mut ctx as *mut Collect as isize)) };
    ctx.out
}

/// Which of a Chromium browser's windows (handle, owning pid, title) count as private: their accessible name says so
/// where their title doesn't, or it isn't known ([`crate::detect::names::WindowPrivacy`], fail closed). Each window's
/// name is read once by UI Automation (a window never stops being private), on a worker with [`ADDRESS_BAR_DEADLINE`],
/// eight windows a look at most; one not read in time is read once more on a later look, and counts as private until
/// it is read. NOT VERIFIED ON HARDWARE: docs/MANUAL_QA.md lists the check.
fn private_windows(windows: Vec<(isize, u32, String)>) -> Vec<isize> {
    use std::sync::{Mutex, OnceLock};
    static KEPT: OnceLock<Mutex<crate::detect::names::WindowPrivacy>> = OnceLock::new();
    let kept = KEPT.get_or_init(Default::default);
    let to_read = kept.lock().unwrap_or_else(|p| p.into_inner()).to_read(&windows);
    if !to_read.is_empty() {
        let names = window_names(to_read.iter().map(|(hwnd, _, _)| *hwnd).collect());
        kept.lock().unwrap_or_else(|p| p.into_inner()).read(&to_read, names.as_deref());
    }
    let kept = kept.lock().unwrap_or_else(|p| p.into_inner());
    windows.iter().filter(|(hwnd, pid, _)| kept.private(*hwnd, *pid)).map(|(hwnd, _, _)| *hwnd).collect()
}

/// The accessible names (UI Automation's Name) of top-level windows, on a worker of its own (COM's multithreaded
/// apartment) with UI Automation's own timeouts; none when it ran out of time ([`ADDRESS_BAR_DEADLINE`]).
fn window_names(handles: Vec<isize>) -> Option<Vec<(isize, String)>> {
    let (send, answer) = std::sync::mpsc::channel();
    let started = std::thread::Builder::new().name("el-window-names".into()).spawn(move || {
        let _ = send.send(read_window_names(&handles));
    });
    if started.is_err() {
        return None;
    }
    answer.recv_timeout(ADDRESS_BAR_DEADLINE).ok()
}

fn read_window_names(handles: &[isize]) -> Vec<(isize, String)> {
    use windows::Win32::Foundation::HWND;
    use windows::Win32::System::Com::{CLSCTX_INPROC_SERVER, COINIT_MULTITHREADED, CoCreateInstance, CoInitializeEx, CoUninitialize};
    use windows::Win32::UI::Accessibility::{CUIAutomation, IUIAutomation, IUIAutomation2};
    use windows::core::Interface;

    if unsafe { CoInitializeEx(None, COINIT_MULTITHREADED) }.is_err() {
        return Vec::new();
    }
    let read = || -> Vec<(isize, String)> {
        let Ok(automation) = (unsafe { CoCreateInstance::<_, IUIAutomation>(&CUIAutomation, None, CLSCTX_INPROC_SERVER) }) else { return Vec::new() };
        if let Ok(timed) = automation.cast::<IUIAutomation2>() {
            let _ = unsafe { timed.SetConnectionTimeout(300) };
            let _ = unsafe { timed.SetTransactionTimeout(300) };
        }
        let mut out = Vec::new();
        for handle in handles.iter().take(crate::detect::names::NAMES_PER_LOOK) {
            let Ok(window) = (unsafe { automation.ElementFromHandle(HWND(*handle as *mut core::ffi::c_void)) }) else { continue };
            if let Ok(name) = unsafe { window.CurrentName() } {
                out.push((*handle, name.to_string()));
            }
        }
        out
    };
    let out = read();
    unsafe { CoUninitialize() };
    out
}

/// How many of a browser's windows have their address bars read.
const WINDOWS_READ: usize = 8;

/// The visible top-level windows (with a title) of the process tree `root`, its own processes' only, [`WINDOWS_READ`] at most.
fn tree_windows(root: u32) -> Vec<windows::Win32::Foundation::HWND> {
    use windows::Win32::Foundation::{HWND, LPARAM};
    use windows::Win32::UI::WindowsAndMessaging::{EnumWindows, GetWindowTextLengthW, GetWindowThreadProcessId, IsWindowVisible};
    use windows::core::BOOL;

    struct Collect {
        own: u32,
        out: Vec<(u32, HWND)>,
    }

    unsafe extern "system" fn each(hwnd: HWND, lparam: LPARAM) -> BOOL {
        // SAFETY: `lparam` is the `&mut Collect` passed to EnumWindows below, alive for the whole enumeration.
        let ctx = unsafe { &mut *(lparam.0 as *mut Collect) };
        let mut pid = 0u32;
        unsafe { GetWindowThreadProcessId(hwnd, Some(&mut pid)) };
        if pid != 0 && pid != ctx.own && unsafe { IsWindowVisible(hwnd) }.as_bool() && unsafe { GetWindowTextLengthW(hwnd) } > 0 {
            ctx.out.push((pid, hwnd));
        }
        BOOL::from(true)
    }

    let mut ctx = Collect { own: std::process::id(), out: Vec::new() };
    let _ = unsafe { EnumWindows(Some(each), LPARAM(&mut ctx as *mut Collect as isize)) };
    let parents = parent_map();
    ctx.out.into_iter().filter(|(pid, _)| descends_from(*pid, root, &parents)).map(|(_, hwnd)| hwnd).take(WINDOWS_READ).collect()
}

/// How long the address bars may take to read: past it the prompt goes on without them (the late answer is dropped).
pub const ADDRESS_BAR_DEADLINE: std::time::Duration = std::time::Duration::from_millis(500);

/// The addresses a browser's windows show in their address bars (UI Automation, CA-A6): the value of the first edit
/// field in the toolbar of each visible window of the tree `root` (Chrome's, Edge's and Brave's address and search bar,
/// Firefox's URL bar). Read once while the browser holds the microphone (again beside a never-record site,
/// `detect::read_again`), on a worker of its own (COM's multithreaded apartment) with UI Automation's own timeouts set; what
/// comes after [`ADDRESS_BAR_DEADLINE`] is dropped (none). An empty bar is a new tab's and left out; a window whose bar can't
/// be read is said to be one (`sites::UNREAD`). The caller keeps the hosts only.
pub fn address_bars(root: u32) -> Option<Vec<String>> {
    let (send, answer) = std::sync::mpsc::channel();
    let started = std::thread::Builder::new().name("el-address-bars".into()).spawn(move || {
        let _ = send.send(read_address_bars(root));
    });
    if started.is_err() {
        return None;
    }
    // None: it ran out of time (the caller tries once more later).
    answer.recv_timeout(ADDRESS_BAR_DEADLINE).ok()
}

fn read_address_bars(root: u32) -> Vec<String> {
    use windows::Win32::System::Com::{CLSCTX_INPROC_SERVER, COINIT_MULTITHREADED, CoCreateInstance, CoInitializeEx, CoUninitialize};
    use windows::Win32::System::Variant::VARIANT;
    use windows::Win32::UI::Accessibility::{
        CUIAutomation, IUIAutomation, IUIAutomation2, TreeScope_Descendants, UIA_ControlTypePropertyId, UIA_EditControlTypeId, UIA_ToolBarControlTypeId,
        UIA_ValueValuePropertyId,
    };
    use windows::core::{BSTR, Interface};

    let handles = tree_windows(root);
    if handles.is_empty() {
        return Vec::new();
    }
    // This worker's own apartment, ended when it is done.
    if unsafe { CoInitializeEx(None, COINIT_MULTITHREADED) }.is_err() {
        return Vec::new();
    }
    let read = || -> Vec<String> {
        let Ok(automation) = (unsafe { CoCreateInstance::<_, IUIAutomation>(&CUIAutomation, None, CLSCTX_INPROC_SERVER) }) else { return Vec::new() };
        // A browser that doesn't answer gives up quickly rather than holding the worker.
        if let Ok(timed) = automation.cast::<IUIAutomation2>() {
            let _ = unsafe { timed.SetConnectionTimeout(300) };
            let _ = unsafe { timed.SetTransactionTimeout(300) };
        }
        let condition = |id: i32| unsafe { automation.CreatePropertyCondition(UIA_ControlTypePropertyId, &VARIANT::from(id)) };
        let (Ok(toolbar), Ok(edit)) = (condition(UIA_ToolBarControlTypeId.0), condition(UIA_EditControlTypeId.0)) else { return Vec::new() };
        let address = |hwnd: windows::Win32::Foundation::HWND| -> Option<String> {
            let window = unsafe { automation.ElementFromHandle(hwnd) }.ok()?;
            // The toolbar first (it comes before the page), then its edit field: the page's own fields are never searched.
            let bar = unsafe { window.FindFirst(TreeScope_Descendants, &toolbar) }.ok()?;
            let field = unsafe { bar.FindFirst(TreeScope_Descendants, &edit) }.ok()?;
            let value = unsafe { field.GetCurrentPropertyValue(UIA_ValueValuePropertyId) }.ok()?;
            BSTR::try_from(&value).ok().map(|text| text.to_string())
        };
        // A window past the last one read, or whose bar can't be read, is a page all the same: its title speaks for it.
        let unread = || crate::detect::sites::UNREAD.to_string();
        let mut out: Vec<String> = Vec::new();
        if handles.len() == WINDOWS_READ {
            out.push(unread());
        }
        for hwnd in handles {
            match address(hwnd) {
                Some(text) if text.trim().is_empty() => {} // a new tab
                Some(text) => out.push(text),
                None => out.push(unread()),
            }
        }
        out
    };
    let out = read();
    unsafe { CoUninitialize() };
    out
}

/// Whether screen help's picked browser window `hwnd` shows a test or exam site in its address bar (PARITY 42, the Mac's
/// tab check): read at the person's press only, from that window alone, once, on a worker of its own (COM's
/// multithreaded apartment) with UI Automation's own timeouts and [`ADDRESS_BAR_DEADLINE`]. No private window's bar is
/// read ([`crate::assist::screen_help::address_may_be_read`]: its title, or a Chromium window's accessible name, read
/// first; a name that can't be read counts as private), nor any window of an app that isn't a browser. The address is
/// looked at on the worker and dropped there: only the yes or no leaves it, and it is never logged, kept or sent. False
/// when it can't tell (no bar, too slow, refused): the title and the picture's text decide then. NOT VERIFIED ON
/// HARDWARE: docs/MANUAL_QA.md lists the check.
pub fn window_on_test_site(hwnd: isize, title: &str, image: &str) -> bool {
    // A window that may never be read starts no worker (its accessible name is read on the worker, for Chromium).
    if !crate::detect::classify::is_browser_image(image) || crate::detect::names::private_window(&[title.to_string()]) {
        return false;
    }
    let (title, image) = (title.to_string(), image.to_string());
    let (send, answer) = std::sync::mpsc::channel();
    let started = std::thread::Builder::new().name("el-test-site".into()).spawn(move || {
        let _ = send.send(read_test_site(hwnd, &title, &image));
    });
    if started.is_err() {
        return false;
    }
    answer.recv_timeout(ADDRESS_BAR_DEADLINE).unwrap_or(false)
}

fn read_test_site(hwnd: isize, title: &str, image: &str) -> bool {
    use windows::Win32::Foundation::HWND;
    use windows::Win32::System::Com::{CLSCTX_INPROC_SERVER, COINIT_MULTITHREADED, CoCreateInstance, CoInitializeEx, CoUninitialize};
    use windows::Win32::System::Variant::VARIANT;
    use windows::Win32::UI::Accessibility::{
        CUIAutomation, IUIAutomation, IUIAutomation2, TreeScope_Descendants, UIA_ControlTypePropertyId, UIA_EditControlTypeId, UIA_ToolBarControlTypeId,
        UIA_ValueValuePropertyId,
    };
    use windows::core::{BSTR, Interface};

    if unsafe { CoInitializeEx(None, COINIT_MULTITHREADED) }.is_err() {
        return false;
    }
    let read = || -> bool {
        let Ok(automation) = (unsafe { CoCreateInstance::<_, IUIAutomation>(&CUIAutomation, None, CLSCTX_INPROC_SERVER) }) else { return false };
        if let Ok(timed) = automation.cast::<IUIAutomation2>() {
            let _ = unsafe { timed.SetConnectionTimeout(300) };
            let _ = unsafe { timed.SetTransactionTimeout(300) };
        }
        let Ok(window) = (unsafe { automation.ElementFromHandle(HWND(hwnd as *mut core::ffi::c_void)) }) else { return false };
        // Private or not first: a window that says so, or whose name can't be read, has no bar read.
        let name = unsafe { window.CurrentName() }.ok().map(|name| name.to_string());
        if !crate::assist::screen_help::address_may_be_read(image, title, name.as_deref()) {
            return false;
        }
        let condition = |id: i32| unsafe { automation.CreatePropertyCondition(UIA_ControlTypePropertyId, &VARIANT::from(id)) };
        let (Ok(toolbar), Ok(edit)) = (condition(UIA_ToolBarControlTypeId.0), condition(UIA_EditControlTypeId.0)) else { return false };
        // The toolbar first (it comes before the page), then its edit field: the page's own fields are never searched.
        let Ok(bar) = (unsafe { window.FindFirst(TreeScope_Descendants, &toolbar) }) else { return false };
        let Ok(field) = (unsafe { bar.FindFirst(TreeScope_Descendants, &edit) }) else { return false };
        let Ok(value) = (unsafe { field.GetCurrentPropertyValue(UIA_ValueValuePropertyId) }) else { return false };
        BSTR::try_from(&value).is_ok_and(|address| crate::assist::screen_help::address_on_test_site(&address.to_string()))
    };
    let on_test = read();
    unsafe { CoUninitialize() };
    on_test
}

/// Walks up to 8 parents of `pid` and returns the first recognised call app. `identity` maps a pid to
/// (image file name, package family name); injectable so the walk is testable without live processes.
pub fn ancestor_app_with(
    pid: u32,
    parents: &std::collections::HashMap<u32, u32>,
    identity: impl Fn(u32) -> (String, Option<String>),
) -> Option<crate::detect::classify::SourceApp> {
    let mut current = pid;
    for _ in 0..8 {
        let parent = *parents.get(&current)?;
        if parent == 0 || parent == current {
            return None; // reached the root, or a self-parented / stale entry
        }
        let (image, pfn) = identity(parent);
        if let Some(app) = crate::detect::classify::classify_windows(&image, pfn.as_deref()) {
            return Some(app);
        }
        current = parent;
    }
    None
}

/// pid → parent pid for every running process (a single toolhelp snapshot).
pub(crate) fn parent_map() -> std::collections::HashMap<u32, u32> {
    use windows::Win32::Foundation::CloseHandle;
    use windows::Win32::System::Diagnostics::ToolHelp::{CreateToolhelp32Snapshot, PROCESSENTRY32W, Process32FirstW, Process32NextW, TH32CS_SNAPPROCESS};

    let mut map = std::collections::HashMap::new();
    let Ok(snapshot) = (unsafe { CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0) }) else { return map };
    let mut entry = PROCESSENTRY32W { dwSize: std::mem::size_of::<PROCESSENTRY32W>() as u32, ..Default::default() };
    if unsafe { Process32FirstW(snapshot, &mut entry) }.is_ok() {
        loop {
            map.insert(entry.th32ProcessID, entry.th32ParentProcessID);
            if unsafe { Process32NextW(snapshot, &mut entry) }.is_err() {
                break;
            }
        }
    }
    let _ = unsafe { CloseHandle(snapshot) };
    map
}

/// The full path of a process's image (`QueryFullProcessImageNameW`); none when it can't be opened.
pub(crate) fn image_path(pid: u32) -> Option<String> {
    use windows::Win32::Foundation::CloseHandle;
    use windows::Win32::System::Threading::{OpenProcess, PROCESS_NAME_FORMAT, PROCESS_QUERY_LIMITED_INFORMATION, QueryFullProcessImageNameW};
    use windows::core::PWSTR;

    let handle = unsafe { OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, false, pid) }.ok()?;
    let mut buf = vec![0u16; 1024];
    let mut len = buf.len() as u32;
    let read = unsafe { QueryFullProcessImageNameW(handle, PROCESS_NAME_FORMAT(0), PWSTR(buf.as_mut_ptr()), &mut len) }.is_ok();
    let _ = unsafe { CloseHandle(handle) };
    (read && len > 0).then(|| String::from_utf16_lossy(&buf[..len as usize]))
}

/// The name an app's file gives itself (its version resource's FileDescription: "Zoiper", "Cisco Webex Meetings"),
/// for the process `pid`; none when it has none or it can't be read.
pub fn app_description(pid: u32) -> Option<String> {
    use windows::Win32::Storage::FileSystem::{GetFileVersionInfoSizeW, GetFileVersionInfoW, VerQueryValueW};
    use windows::core::{HSTRING, w};

    let path = HSTRING::from(image_path(pid)?);
    let size = unsafe { GetFileVersionInfoSizeW(&path, None) };
    if size == 0 {
        return None;
    }
    let mut data = vec![0u8; size as usize];
    unsafe { GetFileVersionInfoW(&path, None, size, data.as_mut_ptr().cast()) }.ok()?;
    let mut found: *mut core::ffi::c_void = std::ptr::null_mut();
    let mut found_len: u32 = 0;
    // SAFETY: `data` holds the version resource just read; an answer points into it, `found_len` bytes long.
    let translations: Vec<u16> = if unsafe { VerQueryValueW(data.as_ptr().cast(), w!("\\VarFileInfo\\Translation"), &mut found, &mut found_len) }.as_bool() && !found.is_null() {
        unsafe { std::slice::from_raw_parts(found as *const u16, found_len as usize / 2) }.to_vec()
    } else {
        Vec::new()
    };
    for table in crate::detect::names::version_string_tables(&translations) {
        let key = HSTRING::from(format!("\\StringFileInfo\\{table}\\FileDescription"));
        let mut text: *mut core::ffi::c_void = std::ptr::null_mut();
        let mut chars: u32 = 0;
        // SAFETY: as above; a string's length is in characters, its closing NUL included.
        if unsafe { VerQueryValueW(data.as_ptr().cast(), &key, &mut text, &mut chars) }.as_bool() && !text.is_null() && chars > 0 {
            let value = String::from_utf16_lossy(unsafe { std::slice::from_raw_parts(text as *const u16, chars as usize) });
            let value = value.trim_end_matches('\0').trim();
            if !value.is_empty() {
                return Some(value.to_string());
            }
        }
    }
    None
}

pub(crate) fn process_identity(pid: u32) -> (String, Option<String>) {
    use windows::Win32::Foundation::CloseHandle;
    use windows::Win32::Storage::Packaging::Appx::GetPackageFamilyName;
    use windows::Win32::System::Threading::{OpenProcess, PROCESS_NAME_FORMAT, PROCESS_QUERY_LIMITED_INFORMATION, QueryFullProcessImageNameW};
    use windows::core::PWSTR;

    let Ok(handle) = (unsafe { OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, false, pid) }) else {
        return (String::new(), None);
    };
    let mut buf = vec![0u16; 1024];
    let mut len = buf.len() as u32;
    let image = if unsafe { QueryFullProcessImageNameW(handle, PROCESS_NAME_FORMAT(0), PWSTR(buf.as_mut_ptr()), &mut len) }.is_ok() {
        String::from_utf16_lossy(&buf[..len as usize])
    } else {
        String::new()
    };
    let mut pfn_len: u32 = 256;
    let mut pfn_buf = vec![0u16; pfn_len as usize];
    let pfn = if unsafe { GetPackageFamilyName(handle, &mut pfn_len, Some(PWSTR(pfn_buf.as_mut_ptr()))) }.0 == 0 {
        Some(String::from_utf16_lossy(&pfn_buf[..pfn_len.saturating_sub(1) as usize]))
    } else {
        None
    };
    let _ = unsafe { CloseHandle(handle) };
    let file = image.rsplit(['\\', '/']).next().unwrap_or("").to_string();
    (file, pfn)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_recording_asks_for_two_seconds_and_stays_with_the_smallest_buffer_where_only_that_one_opens() {
        let ask = |mut room: i64, answers: [Result<(), &str>; 2]| {
            let mut asked = Vec::new();
            let answer = with_room(Channel::Mic, &mut room, |room| {
                asked.push(room);
                answers[asked.len() - 1].map_err(str::to_string)
            });
            (answer, asked, room)
        };
        const NONE: Result<(), String> = Ok(());
        assert_eq!(ask(KEPT_HNS, [Ok(()), Err("never asked")]), (NONE, vec![20_000_000], KEPT_HNS));
        assert_eq!(ask(KEPT_HNS, [Err("too large"), Ok(())]), (NONE, vec![20_000_000, 0], 0), "never asked for again");
        assert_eq!(ask(KEPT_HNS, [Err("too large"), Err("no device")]), (Err("no device".to_string()), vec![20_000_000, 0], KEPT_HNS), "no device is no answer about the room");
        assert_eq!(ask(0, [Ok(()), Err("never asked")]), (NONE, vec![0], 0));
        assert_eq!(ask(0, [Err("no device"), Err("never asked")]), (Err("no device".to_string()), vec![0], 0), "asked once, as before");
    }

    #[test]
    fn a_stream_that_never_sent_anything_gives_its_room_back_but_silence_of_the_computer_does_not() {
        use Ended::{Otherwise, Quiet, Refused};
        for channel in [Channel::Mic, Channel::System] {
            assert!(room_to_blame(channel, false, &Refused));
            assert!(!room_to_blame(channel, false, &Otherwise), "another device, or the device is gone");
            for ended in [Refused, Quiet, Otherwise] {
                assert!(!room_to_blame(channel, true, &ended), "it worked with this room: {ended:?}");
            }
        }
        assert!(room_to_blame(Channel::Mic, false, &Quiet), "a microphone sends in silence too");
        assert!(!room_to_blame(Channel::System, false, &Quiet));
    }

    #[test]
    fn the_thread_that_takes_the_sound_goes_first_and_gives_it_back() {
        use windows::Win32::System::Threading::{GetCurrentThread, GetThreadPriority, THREAD_PRIORITY_NORMAL, THREAD_PRIORITY_TIME_CRITICAL};
        let now = || unsafe { GetThreadPriority(GetCurrentThread()) };
        std::thread::spawn(move || {
            assert!(!matches!(SoundFirst::take(Channel::Mic), SoundFirst::No), "one of the two ways");
            let first = SoundFirst::by_thread(Channel::Mic);
            assert!(matches!(first, SoundFirst::Thread));
            assert_eq!(now(), THREAD_PRIORITY_TIME_CRITICAL.0);
            drop(first);
            assert_eq!(now(), THREAD_PRIORITY_NORMAL.0);
        })
        .join()
        .unwrap();
    }

    /// Their voice the Windows 10 way, forced on a build that has process loopback: CI's Server 2022, which has no sound
    /// devices either. It starts, looks where the call plays (a call app that plays nowhere: this test), falls back to
    /// the default device, says the side is lost when there is none, and stops. desktop-windows.yml runs it with
    /// `ECHOLEDGER_DEBUG_WINDOWS_10_SOUND=1`.
    #[test]
    #[ignore = "needs ECHOLEDGER_DEBUG_WINDOWS_10_SOUND=1 (desktop-windows.yml)"]
    fn windows_10_sound_runs_without_sound_devices_and_falls_back() {
        assert!(forced_windows_10(), "run with {WINDOWS_10_SOUND_ENV}=1");
        // The reading itself answers on any computer: no session of this process anywhere, so the default device.
        let mut routes = WasapiRoutes::new();
        let devices = routes.devices();
        let look = sound_route::look(&mut routes, Some(std::process::id()), true);
        assert_eq!(sound_route::choose(&look, &HashMap::new(), None, &|_| false), Listen::Default);
        eprintln!("{} sound device(s) to play on", devices.len());

        sound_route::set_call_app(Some(std::process::id()));
        let (tx, _rx) = std::sync::mpsc::channel();
        let mut backend = WindowsBackend::start(Streams { mic: false, system: true }, tx).expect("starts");
        assert_eq!(backend.kind(), BackendKind::EndpointLoopback, "the Windows 10 way");
        // Two looks, and the time a missing device takes to be said.
        std::thread::sleep(Duration::from_secs(5));
        let notices = backend.take_notices();
        let stopping = Instant::now();
        backend.stop();
        sound_route::set_call_app(None);
        // A wait between tries (at most 3 s) ends before the thread does; the follow's thread wakes at once.
        assert!(stopping.elapsed() < crate::audio::devices::LONGEST_RETRY + Duration::from_millis(1_500), "{:?}", stopping.elapsed());
        if devices.is_empty() {
            assert!(notices.contains(&DeviceNotice::Lost { channel: Channel::System }), "no device: said, the recording goes on ({notices:?})");
        }
        assert!(!notices.iter().any(|n| matches!(n, DeviceNotice::Followed { .. })), "nothing to follow: {notices:?}");
    }
}
