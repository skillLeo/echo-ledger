//! macOS 14.4+ capture: a Core Audio process tap (all processes except EchoLedger) combined with the chosen
//! microphone (`inputDevice`, else the default input device) in one private aggregate device, read by a single IOProc so mic and system audio share one
//! clock (docs/research/desktop-audio-native.md §3). A device that changes or goes during a recording closes the stream
//! and opens another on the new devices (`audio::devices`).
//!
//! NOT VERIFIED ON HARDWARE (the tests never open a real tap): the input-buffer → channel mapping below assumes the
//! sub-device streams come in list order and precede the tap's (`mic_buffer`). docs/MANUAL_QA.md lists the check.

use std::ffi::c_void;
use std::ptr::NonNull;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, AtomicUsize, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender, TryRecvError, channel};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use block2::RcBlock;
use dispatch2::DispatchQueue;
use objc2::AnyThread;
use objc2_core_audio::*;
use objc2_core_audio_types::{AudioBufferList, AudioTimeStamp, AudioTimeStampFlags};
use objc2_core_foundation::{CFArray, CFBoolean, CFDictionary, CFRetained, CFString, CFType};
use objc2_foundation::{NSArray, NSNumber};

use super::{CaptureBackend, Streams};
use crate::audio::devices::{CaptureHost, DeviceLog, DeviceNotice, Route, Supervisor};
use crate::audio::dsp::{Resampler, downmix_to_mono};
use crate::audio::sound_stops::{self, BlockClock, Brought, Heard, Look, Meter, Step, Stops, Trial};
use crate::audio::types::{AudioChunk, BackendKind, CaptureError, Channel, TARGET_RATE};

/// The name of our aggregate device: the prefix and the process id.
const AGGREGATE_PREFIX: &str = "EchoLedger-";

struct RawPacket {
    mic: Vec<f32>,
    system: Vec<f32>,
    ts_ns: u64,
}

/// Signature of the IOProc block (`AudioDeviceIOBlock` in AudioHardware.h): now, input data, input time, output
/// data, output time.
type IoBlock = dyn Fn(NonNull<AudioTimeStamp>, NonNull<AudioBufferList>, NonNull<AudioTimeStamp>, NonNull<AudioBufferList>, NonNull<AudioTimeStamp>);

/// One open capture: the tap and the aggregate device built on one set of devices. A device change closes it and opens
/// another (`MacHost`); the recorder's timeline fills the gap from the host clock, which they all share.
pub struct Stream {
    aggregate: AudioObjectID,
    tap: AudioObjectID,
    proc_id: AudioDeviceIOProcID,
    block: Option<RcBlock<IoBlock>>,
    _queue: dispatch2::DispatchRetained<DispatchQueue>,
    worker: Option<JoinHandle<()>>,
    /// Tells the worker to end once what is queued is written.
    finish: Arc<AtomicBool>,
    /// Gives the worker the recorder ([`Stream::records_to`]). Until then what this stream takes waits in its queue, and
    /// without it the worker throws it away: another stream recorded meanwhile.
    recorder: Option<Sender<Sender<AudioChunk>>>,
    /// The stops of the system's sound that this stream went through.
    stops: Arc<Stops>,
    /// What the microphone and the tap brought.
    heard: Arc<(Brought, Brought)>,
    /// IOProc calls so far: a device that dies without telling anyone stops counting.
    packets: Arc<AtomicU64>,
    /// When its opening began, for [`super::tap_held_back`].
    opened_at: Instant,
    /// The rate the worker's resamplers were made for.
    device_rate: u32,
    /// Set while this stream's tap takes in our own sound too ([`own_sound_left_out`]).
    _hears_us: Option<HearsUs>,
}

// SAFETY: the Core Audio objects are plain ids, usable from any thread; the block and queue are only kept alive here.
unsafe impl Send for Stream {}

impl Stream {
    fn records_to(&mut self, tx: Sender<AudioChunk>) {
        if let Some(recorder) = self.recorder.take() {
            let _ = recorder.send(tx);
        }
    }

    fn look(&self) -> Look {
        Look { blocks: self.packets.load(Ordering::Relaxed), stops: self.stops.count(), mic: self.heard.0.so_far(), other: self.heard.1.so_far() }
    }
}

/// A second stream beside the running one, from its opening on. Dropped, it closes, also when it opens only later.
struct Beside {
    opening: Receiver<Result<Stream, String>>,
    opened: Option<Stream>,
    trial: Trial,
    since: Instant,
}

/// The capture of one recording: keeps a [`Stream`] open on the right devices until it is stopped (`devices.rs`).
pub struct MacBackend {
    stop: Arc<AtomicBool>,
    log: DeviceLog,
    watcher: Option<JoinHandle<()>>,
    /// Why the system side could not open (`MacHost`).
    system_failure: Arc<std::sync::Mutex<Option<String>>>,
    /// Asks the watcher to open the stream again with a new tap.
    retry: Arc<AtomicBool>,
    /// IOProc calls whose tap buffer carried no data (`open_stream`), across the streams of this recording.
    tap_empty: Arc<AtomicU64>,
}

pub(crate) fn address(selector: AudioObjectPropertySelector, scope: AudioObjectPropertyScope) -> AudioObjectPropertyAddress {
    AudioObjectPropertyAddress { mSelector: selector, mScope: scope, mElement: kAudioObjectPropertyElementMain }
}

pub(crate) unsafe fn get_u32(object: AudioObjectID, selector: AudioObjectPropertySelector, scope: AudioObjectPropertyScope, qualifier: Option<&i32>) -> Option<u32> {
    let addr = address(selector, scope);
    let mut value: u32 = 0;
    let mut size = std::mem::size_of::<u32>() as u32;
    let (q_size, q_ptr) = match qualifier {
        Some(q) => (std::mem::size_of::<i32>() as u32, q as *const i32 as *const c_void),
        None => (0, std::ptr::null()),
    };
    let status = unsafe {
        AudioObjectGetPropertyData(object, NonNull::from(&addr), q_size, q_ptr, NonNull::from(&mut size), NonNull::from(&mut value).cast())
    };
    (status == 0).then_some(value)
}

pub(crate) unsafe fn get_f64(object: AudioObjectID, selector: AudioObjectPropertySelector) -> Option<f64> {
    let addr = address(selector, kAudioObjectPropertyScopeGlobal);
    let mut value: f64 = 0.0;
    let mut size = std::mem::size_of::<f64>() as u32;
    let status = unsafe {
        AudioObjectGetPropertyData(object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::from(&mut value).cast())
    };
    (status == 0).then_some(value)
}

unsafe fn device_uid(device: AudioObjectID) -> Option<String> {
    unsafe { string_property(device, kAudioDevicePropertyDeviceUID) }
}

unsafe fn device_name(device: AudioObjectID) -> Option<String> {
    unsafe { string_property(device, kAudioObjectPropertyName) }
}

/// The connected devices with input streams (`input_devices` command); the default input device is marked, and
/// Bluetooth ones are told by their transport type (else by their name).
pub fn input_devices() -> Vec<super::InputDevice> {
    unsafe { input_devices_inner() }
}

/// How many samples a second the input device sends (its nominal rate).
pub fn mic_rate(uid: &str) -> Option<u32> {
    // SAFETY: plain property reads of the device.
    let rate = unsafe { get_f64(device_with_uid(uid)?, kAudioDevicePropertyNominalSampleRate) }?;
    (rate > 0.0).then_some(rate as u32)
}

/// The system's default output device (V23-25's headphones; a call app's own speaker choice can differ): its name, what
/// it is from its transport type and, built in, its data source (the headphone jack or the speakers), and Bluetooth
/// from its transport (else its name).
pub fn output_device() -> Option<super::OutputDevice> {
    describe_output(default_output()?).map(|described| described.output)
}

/// The id of the system's default output device.
pub(crate) fn default_output() -> Option<AudioObjectID> {
    let system_object = kAudioObjectSystemObject as AudioObjectID;
    // SAFETY: a plain property read of the system object.
    unsafe { get_u32(system_object, kAudioHardwarePropertyDefaultOutputDevice, kAudioObjectPropertyScopeGlobal, None) }.filter(|&d| d != 0)
}

/// An output device and what it was told by, read once: a proof plays only while the data source is still this one.
pub(crate) struct DescribedOutput {
    pub output: super::OutputDevice,
    pub transport: Option<u32>,
    pub data_source: Option<u32>,
}

pub(crate) fn describe_output(device: AudioObjectID) -> Option<DescribedOutput> {
    // SAFETY: plain property reads of the device.
    let name = unsafe { device_name(device) }?;
    let transport = unsafe { get_u32(device, kAudioDevicePropertyTransportType, kAudioObjectPropertyScopeGlobal, None) };
    let data_source = unsafe { get_u32(device, kAudioDevicePropertyDataSource, kAudioObjectPropertyScopeOutput, None) };
    let bus = match transport {
        Some(kind) if kind == kAudioDeviceTransportTypeBluetooth || kind == kAudioDeviceTransportTypeBluetoothLE => super::MicBus::Bluetooth,
        Some(_) => super::MicBus::Other,
        None => super::MicBus::Unknown,
    };
    let bluetooth = super::is_bluetooth_mic(bus, &name);
    let output = super::OutputDevice { name, bluetooth, form: super::form_of_mac_output(transport, data_source) };
    Some(DescribedOutput { output, transport, data_source })
}

unsafe fn input_devices_inner() -> Vec<super::InputDevice> {
    let system_object = kAudioObjectSystemObject as AudioObjectID;
    let default = unsafe { get_u32(system_object, kAudioHardwarePropertyDefaultInputDevice, kAudioObjectPropertyScopeGlobal, None) };
    let ids = unsafe { all_devices() };
    ids.into_iter()
        .filter(|&device| unsafe { input_stream_channels(device) }.iter().sum::<u32>() > 0)
        .filter_map(|device| {
            let id = unsafe { device_uid(device) }?;
            let name = unsafe { device_name(device) }.unwrap_or_else(|| "Microphone".into());
            // Our own private aggregate device is listed to us while a recording runs.
            if name.starts_with(AGGREGATE_PREFIX) {
                return None;
            }
            let bus = match unsafe { get_u32(device, kAudioDevicePropertyTransportType, kAudioObjectPropertyScopeGlobal, None) } {
                Some(kind) if kind == kAudioDeviceTransportTypeBluetooth || kind == kAudioDeviceTransportTypeBluetoothLE => super::MicBus::Bluetooth,
                Some(_) => super::MicBus::Other,
                None => super::MicBus::Unknown,
            };
            let bluetooth = super::is_bluetooth_mic(bus, &name);
            Some(super::InputDevice { id, name, is_default: Some(device) == default, bluetooth })
        })
        .collect()
}

/// A CFString property of an audio object (the getter follows the Create rule).
unsafe fn string_property(device: AudioObjectID, selector: AudioObjectPropertySelector) -> Option<String> {
    let addr = address(selector, kAudioObjectPropertyScopeGlobal);
    let mut uid: *const CFString = std::ptr::null();
    let mut size = std::mem::size_of::<*const CFString>() as u32;
    let status = unsafe {
        AudioObjectGetPropertyData(device, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::from(&mut uid).cast())
    };
    if status != 0 || uid.is_null() {
        return None;
    }
    // The getter follows the Create rule: we own the returned CFString.
    let owned: CFRetained<CFString> = unsafe { CFRetained::from_raw(NonNull::new_unchecked(uid as *mut CFString)) };
    Some(owned.to_string())
}

/// Channel counts of each input stream of `device` (kAudioDevicePropertyStreamConfiguration, input scope).
unsafe fn input_stream_channels(device: AudioObjectID) -> Vec<u32> {
    let addr = address(kAudioDevicePropertyStreamConfiguration, kAudioObjectPropertyScopeInput);
    let mut size: u32 = 0;
    if unsafe { AudioObjectGetPropertyDataSize(device, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size)) } != 0 || size == 0 {
        return Vec::new();
    }
    let mut storage = vec![0u8; size as usize];
    let status = unsafe {
        AudioObjectGetPropertyData(device, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::new_unchecked(storage.as_mut_ptr().cast()))
    };
    if status != 0 {
        return Vec::new();
    }
    let list = unsafe { &*(storage.as_ptr() as *const AudioBufferList) };
    let buffers = unsafe { std::slice::from_raw_parts(list.mBuffers.as_ptr(), list.mNumberBuffers as usize) };
    buffers.iter().map(|b| b.mNumberChannels).collect()
}

fn cfstr(key: &std::ffi::CStr) -> CFRetained<CFString> {
    CFString::from_str(key.to_str().unwrap_or_default())
}

/// Every audio device the system knows.
unsafe fn all_devices() -> Vec<AudioObjectID> {
    let system_object = kAudioObjectSystemObject as AudioObjectID;
    let addr = address(kAudioHardwarePropertyDevices, kAudioObjectPropertyScopeGlobal);
    let mut size: u32 = 0;
    if unsafe { AudioObjectGetPropertyDataSize(system_object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size)) } != 0 || size == 0 {
        return Vec::new();
    }
    let mut ids: Vec<AudioObjectID> = vec![0; size as usize / std::mem::size_of::<AudioObjectID>()];
    let status = unsafe {
        AudioObjectGetPropertyData(system_object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::new_unchecked(ids.as_mut_ptr().cast()))
    };
    if status != 0 { Vec::new() } else { ids }
}

unsafe fn device_with_uid(uid: &str) -> Option<AudioObjectID> {
    unsafe { all_devices() }.into_iter().find(|&device| unsafe { device_uid(device) }.as_deref() == Some(uid))
}

/// Which input buffer of the aggregate is the microphone (pure). The sub-devices' streams come in list order and the
/// tap's last, and the output device is listed first, so a USB headset used as output puts its own microphone's streams
/// ahead of another chosen microphone. The same device for both is listed once. `tap`: the aggregate has the tap (all
/// but a call whose tap could not open, `open_keeping_mic`).
pub fn mic_buffer(buffers: usize, output_input_streams: usize, same_device: bool, tap: bool) -> Option<usize> {
    let at = if same_device { 0 } else { output_input_streams };
    // With a tap, the last buffer is the tap's.
    (at + usize::from(tap) < buffers).then_some(at)
}

/// The sub-devices of the aggregate (pure): the output first, the microphone after it when it is another device.
pub fn subdevice_uids<'a>(output: &'a str, mic: Option<&'a str>) -> Vec<&'a str> {
    let mut uids = vec![output];
    if let Some(mic) = mic.filter(|m| *m != output) {
        uids.push(mic);
    }
    uids
}

/// Our process in Core Audio's list; none while the system has not seen it use sound.
pub fn own_process_object() -> Option<AudioObjectID> {
    let system_object = kAudioObjectSystemObject as AudioObjectID;
    let pid = std::process::id() as i32;
    // SAFETY: a plain property read of the system object, with the pid it asks for.
    unsafe { get_u32(system_object, kAudioHardwarePropertyTranslatePIDToProcessObject, kAudioObjectPropertyScopeGlobal, Some(&pid)) }.filter(|&id| id != 0)
}

/// How many taps open now take in our own sound: when they were made, the system had no process object of ours to leave
/// out.
static HEARING_US: AtomicUsize = AtomicUsize::new(0);

/// Counts one such tap, from just before it is made until it is closed.
struct HearsUs;

impl HearsUs {
    fn new() -> Self {
        HEARING_US.fetch_add(1, Ordering::SeqCst);
        Self
    }
}

impl Drop for HearsUs {
    fn drop(&mut self) {
        HEARING_US.fetch_sub(1, Ordering::SeqCst);
    }
}

/// Whether every recording's tap open now leaves our own sound out (with none open, nothing hears it). It follows the
/// streams: one opened again on another device counts by its own tap. One atomic read, so a proof's audio callback can
/// ask too.
pub fn own_sound_left_out() -> bool {
    HEARING_US.load(Ordering::SeqCst) == 0
}

/// The longest a recording's start waits for the warm-up: a Bluetooth output can take a second to wake.
pub const WARM_UP_WAIT: Duration = Duration::from_millis(300);
/// The warm-up closes the output after this long, whatever became of the recording it was for.
const WARM_UP_LONGEST: Duration = Duration::from_secs(3);

/// Our output, open and silent on a thread of its own; dropped, it closes there and nobody waits for it.
pub struct WarmUp {
    _open: Sender<()>,
}

/// A tap leaves out only a process Core Audio knows, and it knows one only once that process has used sound. So the
/// output opens here, in silence, before the first tap is made; else the first proof of a call would stand in the other
/// side's track. Held until the recording's own stream runs, so our process is not forgotten in between.
///
/// It never holds a recording up: it runs on its own thread and is waited for at most `wait`. None when it is not
/// needed (the system knows us already), not done in time, or failed: the recording then starts as it would without it,
/// and [`own_sound_left_out`] says what became of its tap.
pub fn warm_up(wait: Duration) -> Option<WarmUp> {
    if own_process_object().is_some() {
        return None;
    }
    let (open, closed) = channel::<()>();
    let (known, waiting) = channel::<()>();
    std::thread::Builder::new()
        .name("el-audio-warm-up".into())
        .spawn(move || {
            let Some(device) = default_output() else { return };
            let silence = match crate::audio::play::macos::Silence::open(device) {
                Ok(silence) => silence,
                Err(error) => return eprintln!("[echoledger] capture: the output did not warm up ({error})"),
            };
            let since = Instant::now();
            while own_process_object().is_none() {
                if since.elapsed() >= WARM_UP_LONGEST {
                    return;
                }
                std::thread::sleep(Duration::from_millis(5));
            }
            // Answers at once when nobody waits any more; the output closes then.
            if known.send(()).is_ok() {
                let _ = closed.recv_timeout(WARM_UP_LONGEST);
            }
            drop(silence);
        })
        .ok()?;
    waiting.recv_timeout(wait).ok()?;
    Some(WarmUp { _open: open })
}

/// [`warm_up`] before a recording's stream with a tap, once the app plays proofs; until then a recording opens exactly
/// as it always did.
fn before_tap(streams: Streams) -> Option<WarmUp> {
    if !crate::audio::play::ON {
        return None;
    }
    if streams.system { warm_up(WARM_UP_WAIT) } else { None }
}

/// The Mac side of [`Supervisor`]: reads the default devices and opens streams.
struct MacHost {
    streams: Streams,
    tx: Sender<AudioChunk>,
    /// Why the stream open now has no system side (its tap could not open); the microphone records on.
    system_failure: Arc<std::sync::Mutex<Option<String>>>,
    tap_empty: Arc<AtomicU64>,
    /// A stream with the tap gave nothing at all (BA-01): the streams after it leave the tap out, until System Audio
    /// Recording is tried again.
    tap_held_back: bool,
    /// Whether a stop of the system's sound breaks a tap on this macOS ([`sound_stops::breaks_taps`]).
    stops_break: bool,
    beside: Option<Beside>,
    meter: Meter,
    /// The last change-over, until its line in the log is written: the line so far, the other side then, and when.
    changed: Option<(String, Heard, Instant)>,
}

impl MacHost {
    /// Opens a stream on `route`: with its tap, else for a call without it, so the microphone still records. A voice
    /// note of the microphone never has the tap, and nor does a call once its tap held a stream back.
    fn open_on(&self, route: &Route) -> Result<Stream, CaptureError> {
        let wanted = if self.tap_held_back { Streams { mic: true, system: false } } else { self.streams };
        // Held until this returns: our own stream runs by then.
        let _warm = before_tap(wanted);
        let opened_at = Instant::now();
        let (mut stream, failure) = super::open_keeping_mic(wanted, |with_tap| {
            let streams = if with_tap { wanted } else { Streams { mic: true, system: false } };
            unsafe { open_stream(route, streams, with_tap, self.tap_empty.clone(), opened_at, false) }
        })?;
        stream.records_to(self.tx.clone());
        let failure = if self.tap_held_back { Some(super::TAP_GAVE_NOTHING.to_owned()) } else { failure };
        *self.system_failure.lock().unwrap_or_else(|p| p.into_inner()) = failure;
        Ok(stream)
    }
}

impl MacHost {
    /// Writes the line of the last change-over, with how loud the other side was in the second after it, when it is known.
    fn say_changed(&mut self, other: Option<Heard>) {
        if let Some((line, then, _)) = self.changed.take() {
            let after = other.map_or("not known, the stream ended".into(), |now| now.since(then).says());
            eprintln!("[echoledger] capture: {line}; in the second after the change: {after}");
        }
    }
}

impl CaptureHost for MacHost {
    type Stream = Stream;

    fn want(&self) -> Route {
        let system_object = kAudioObjectSystemObject as AudioObjectID;
        let default = |selector| unsafe { get_u32(system_object, selector, kAudioObjectPropertyScopeGlobal, None) }.filter(|&d| d != 0).and_then(|d| unsafe { device_uid(d) });
        // The chosen microphone while it is connected, else the default input device.
        let mic = self.streams.mic.then(|| super::preferred_mic().filter(|chosen| input_devices().iter().any(|d| d.id == *chosen)).or_else(|| default(kAudioHardwarePropertyDefaultInputDevice))).flatten();
        Route { mic, output: default(kAudioHardwarePropertyDefaultOutputDevice) }
    }

    fn open(&mut self, route: &Route) -> Result<Stream, String> {
        self.open_on(route).map_err(|e| e.to_string())
    }

    fn close(&mut self, stream: Stream) {
        let (packets, open_for) = (stream.packets.load(Ordering::Relaxed), stream.opened_at.elapsed());
        if packets == 0 {
            eprintln!("[echoledger] capture: the stream gave no audio in {} ms (system tap: {})", open_for.as_millis(), stream.tap != 0);
        }
        if !self.tap_held_back && super::tap_held_back(stream.tap != 0, self.streams, packets, open_for) {
            eprintln!("[echoledger] capture: opening it again without the system tap; the microphone records alone");
            self.tap_held_back = true;
        }
        self.say_changed(None);
        drop(stream);
    }

    fn packets(&self, stream: &Stream) -> u64 {
        stream.packets.load(Ordering::Relaxed)
    }

    fn rate_moved(&self, stream: &Stream) -> bool {
        unsafe { get_f64(stream.aggregate, kAudioDevicePropertyNominalSampleRate) }.is_some_and(|rate| rate as u32 != stream.device_rate)
    }

    fn device_name(&self, id: &str) -> Option<String> {
        unsafe { device_with_uid(id).and_then(|device| device_name(device)) }
    }

    fn stops(&mut self, stream: &Stream, now: Instant) -> u64 {
        // Only a tap loses its sound for good; without one there is nothing to heal.
        if !self.stops_break || stream.tap == 0 {
            return 0;
        }
        let look = stream.look();
        self.meter.look(look, now);
        if self.changed.as_ref().is_some_and(|(_, _, at)| now.saturating_duration_since(*at) >= Duration::from_secs(1)) {
            self.say_changed(Some(look.other));
        }
        look.stops
    }

    fn begin_beside(&mut self, route: &Route, running: &Stream) {
        let (tell, opening) = channel();
        let (route, streams, tap_empty, since) = (route.clone(), self.streams, self.tap_empty.clone(), Instant::now());
        // In a thread of its own: Core Audio may take its time, and Pause, Stop and a changed device do not wait for it. When
        // the thread cannot be made, `opening` says so. When nobody waits any more, the stream closes in there.
        let _ = std::thread::Builder::new().name("el-audio-beside".into()).spawn(move || {
            let _ = tell.send(unsafe { open_stream(&route, streams, true, tap_empty, since, true) }.map_err(|e| e.to_string()));
        });
        self.beside = Some(Beside { opening, opened: None, trial: Trial::new(running.stops.count()), since });
    }

    fn beside(&mut self, running: &Stream, now: Instant) -> Step {
        const NOT_OPEN: Step = Step::Failed("it could not be opened");
        let Some(beside) = &mut self.beside else { return NOT_OPEN };
        if beside.opened.is_none() {
            match beside.opening.try_recv() {
                Ok(Ok(stream)) => beside.opened = Some(stream),
                Ok(Err(why)) => {
                    eprintln!("[echoledger] capture: the second stream did not open: {why}");
                    return NOT_OPEN;
                }
                Err(TryRecvError::Disconnected) => return NOT_OPEN,
                Err(TryRecvError::Empty) => {}
            }
        }
        // The running one first: a stop between the two looks is then seen in the new one.
        let old = running.look();
        beside.trial.look(old, beside.opened.as_ref().map(Stream::look), now)
    }

    fn take_over(&mut self, old: Stream, now: Instant) -> Stream {
        let Some(Beside { opened: Some(mut new), since, .. }) = self.beside.take() else { return old };
        let stood = old.stops.longest_ms();
        // All the old one took is in the recorder's channel when it is dropped. What both took is written once: the
        // recorder's timeline leaves out what lies before its end.
        drop(old);
        new.records_to(self.tx.clone());
        self.say_changed(None);
        let line = format!("the system's sound had stood still for {stood} ms; a new tap and device took over after {} ms; the other side in the second before the stop: {}", since.elapsed().as_millis(), self.meter.before().says());
        self.changed = Some((line, new.look().other, now));
        new
    }

    fn drop_beside(&mut self) {
        self.beside = None;
    }
}

impl MacBackend {
    /// Opens the first stream (its error is the recording's) and watches the devices from then on.
    pub fn start(streams: Streams, tx: Sender<AudioChunk>) -> Result<Self, CaptureError> {
        let system_failure = Arc::new(std::sync::Mutex::new(None));
        let tap_empty = Arc::new(AtomicU64::new(0));
        let mut host = MacHost {
            streams,
            tx,
            system_failure: system_failure.clone(),
            tap_empty: tap_empty.clone(),
            tap_held_back: false,
            stops_break: sound_stops::breaks_taps(crate::mac_check::native::version().0),
            beside: None,
            meter: Meter::default(),
            changed: None,
        };
        let route = host.want();
        let first = host.open_on(&route)?;
        let mut supervisor = Supervisor::new(first, route, streams.mic, streams.system, Instant::now());
        let stop = Arc::new(AtomicBool::new(false));
        let retry = Arc::new(AtomicBool::new(false));
        let log = DeviceLog::default();
        let (watching, notices, retrying) = (stop.clone(), log.clone(), retry.clone());
        let watcher = std::thread::Builder::new()
            .name("el-audio-devices".into())
            .spawn(move || {
                'watch: loop {
                    for _ in 0..10 {
                        if watching.load(Ordering::SeqCst) {
                            break 'watch;
                        }
                        if retrying.swap(false, Ordering::SeqCst) {
                            // System Audio Recording allowed meanwhile: a new tap, on the same devices.
                            host.tap_held_back = false;
                            supervisor.restart(&mut host, Instant::now());
                        }
                        supervisor.renew(&mut host, Instant::now());
                        std::thread::sleep(Duration::from_millis(100));
                    }
                    for notice in supervisor.tick(&mut host, Instant::now()) {
                        notices.push(notice);
                    }
                }
                // This one first: what is said after the press on Pause or Stop is not recorded. A second one closes with
                // `host`, or by itself when it opens only later.
                drop(supervisor.take_stream());
                host.say_changed(None);
            })
            .map_err(|e| CaptureError::Device(e.to_string()))?;
        Ok(Self { stop, log, watcher: Some(watcher), system_failure, retry, tap_empty })
    }
}

/// Builds the tap and the aggregate device on `route` and starts them. Without `with_tap` (a call whose tap could not
/// open) the aggregate has the devices only and records the microphone.
///
/// The stream keeps what it takes until [`Stream::records_to`]. `beside`: another one runs on the same devices, so this
/// one does not wait for a first sound of another program (tap auto start): that is no moment to wait in.
unsafe fn open_stream(route: &Route, streams: Streams, with_tap: bool, tap_empty: Arc<AtomicU64>, opened_at: Instant, beside: bool) -> Result<Stream, CaptureError> {
    let output_uid = route.output.clone().ok_or_else(|| CaptureError::Device("no default output device".into()))?;
    let input_uid = route.mic.clone().filter(|_| streams.mic);
    let same_device = input_uid.as_deref() == Some(output_uid.as_str());
    let output_inputs = unsafe { device_with_uid(&output_uid).map(|device| input_stream_channels(device).len()) }.unwrap_or(0);

    // Exclude our own process object (0 if we have not done audio I/O yet — then nothing is excluded: [`warm_up`]).
    let own = own_process_object();
    let hears_us = (with_tap && own.is_none()).then(HearsUs::new);
    let numbers: Vec<_> = own.into_iter().map(NSNumber::new_u32).collect();
    let excluded = NSArray::from_retained_slice(&numbers);
    let description = unsafe { CATapDescription::initStereoGlobalTapButExcludeProcesses(CATapDescription::alloc(), &excluded) };
    unsafe { description.setPrivate(true) };
    let tap_uid = unsafe { description.UUID() }.UUIDString().to_string();
    let mut tap: AudioObjectID = 0;
    if with_tap {
        let status = unsafe { AudioHardwareCreateProcessTap(Some(&description), &mut tap) };
        if status != 0 {
            return Err(CaptureError::Permission(format!("system audio tap (OSStatus {status}); allow System Audio Recording")));
        }
    }

    // Aggregate: output as main sub-device, optional mic sub-device (drift-compensated), tap (drift-compensated).
    let yes: &CFType = CFBoolean::new(true);
    let no: &CFType = CFBoolean::new(false);
    let mut subdevices: Vec<CFRetained<CFDictionary<CFString, CFType>>> = Vec::new();
    for (i, uid) in subdevice_uids(&output_uid, input_uid.as_deref()).into_iter().enumerate() {
        subdevices.push(if i == 0 {
            CFDictionary::<CFString, CFType>::from_slices(&[&*cfstr(kAudioSubDeviceUIDKey)], &[&*CFString::from_str(uid)])
        } else {
            CFDictionary::<CFString, CFType>::from_slices(&[&*cfstr(kAudioSubDeviceUIDKey), &*cfstr(kAudioSubDeviceDriftCompensationKey)], &[&*CFString::from_str(uid), yes])
        });
    }
    let tap_entry = CFDictionary::<CFString, CFType>::from_slices(
        &[&*cfstr(kAudioSubTapUIDKey), &*cfstr(kAudioSubTapDriftCompensationKey)],
        &[&*CFString::from_str(&tap_uid), yes],
    );
    let sub_refs: Vec<&CFDictionary<CFString, CFType>> = subdevices.iter().map(|d| &**d).collect();
    let sub_array = CFArray::from_objects(&sub_refs);
    let tap_array = if with_tap { CFArray::from_objects(&[&*tap_entry]) } else { CFArray::from_objects(&[] as &[&CFDictionary<CFString, CFType>]) };
    let aggregate_uid = uuid::Uuid::new_v4().to_string();
    let keys = [
        &*cfstr(kAudioAggregateDeviceUIDKey),
        &*cfstr(kAudioAggregateDeviceNameKey),
        &*cfstr(kAudioAggregateDeviceMainSubDeviceKey),
        &*cfstr(kAudioAggregateDeviceIsPrivateKey),
        &*cfstr(kAudioAggregateDeviceIsStackedKey),
        &*cfstr(kAudioAggregateDeviceTapAutoStartKey),
        &*cfstr(kAudioAggregateDeviceSubDeviceListKey),
        &*cfstr(kAudioAggregateDeviceTapListKey),
    ];
    let name = CFString::from_str(&format!("{AGGREGATE_PREFIX}{}", std::process::id()));
    let uid_value = CFString::from_str(&aggregate_uid);
    let main_value = CFString::from_str(&output_uid);
    let values: [&CFType; 8] = [&uid_value, &name, &main_value, yes, no, if with_tap && !beside { yes } else { no }, sub_array.as_ref(), tap_array.as_ref()];
    let dictionary = CFDictionary::<CFString, CFType>::from_slices(&keys, &values);
    let mut aggregate: AudioObjectID = 0;
    let status = unsafe { AudioHardwareCreateAggregateDevice(dictionary.as_opaque(), NonNull::from(&mut aggregate)) };
    if status != 0 {
        if with_tap {
            unsafe { AudioHardwareDestroyProcessTap(tap) };
        }
        return Err(CaptureError::Device(format!("aggregate device (OSStatus {status})")));
    }

    let device_rate = unsafe { get_f64(aggregate, kAudioDevicePropertyNominalSampleRate) }.unwrap_or(48_000.0) as u32;
    let stream_channels = unsafe { input_stream_channels(aggregate) };
    eprintln!("[echoledger] macOS aggregate input streams (channels): {stream_channels:?}");
    let has_mic = input_uid.is_some();

    // IOProc copies into a channel; a worker thread downmixes + resamples to 16 kHz (no heavy work on the HAL thread).
    let (raw_tx, raw_rx) = channel::<RawPacket>();
    let packets = Arc::new(AtomicU64::new(0));
    let counted = packets.clone();
    let stops = Arc::new(Stops::default());
    let (stopped, block_clock) = (stops.clone(), BlockClock::default());
    let heard = Arc::new((Brought::default(), Brought::default()));
    let hears = heard.clone();
    let block = RcBlock::new(
        move |_now: NonNull<AudioTimeStamp>, input: NonNull<AudioBufferList>, in_time: NonNull<AudioTimeStamp>, _out: NonNull<AudioBufferList>, _out_time: NonNull<AudioTimeStamp>| {
            counted.fetch_add(1, Ordering::Relaxed);
            let list = unsafe { input.as_ref() };
            let buffers = unsafe { std::slice::from_raw_parts(list.mBuffers.as_ptr(), list.mNumberBuffers as usize) };
            // Every buffer of a block is of the same moment and has as many frames.
            let frames = buffers.iter().filter(|b| b.mNumberChannels > 0).map(|b| b.mDataByteSize as usize / 4 / b.mNumberChannels as usize).max().unwrap_or(0);
            let time = unsafe { in_time.as_ref() };
            block_clock.block(time.mFlags.contains(AudioTimeStampFlags::SampleTimeValid).then_some(time.mSampleTime), frames, device_rate, &stopped);
            let read = |i: usize| -> Vec<f32> {
                let b = &buffers[i];
                if b.mData.is_null() || b.mNumberChannels == 0 {
                    return Vec::new();
                }
                let samples = unsafe { std::slice::from_raw_parts(b.mData as *const f32, b.mDataByteSize as usize / 4) };
                downmix_to_mono(samples, b.mNumberChannels as usize)
            };
            let mic = mic_buffer(buffers.len(), output_inputs, same_device, with_tap).filter(|_| has_mic).map(read).unwrap_or_default();
            let system = buffers.len().checked_sub(1).filter(|_| with_tap).map(read).unwrap_or_default();
            // A tap macOS does not let through gives buffers with no data (mDataByteSize 0), unlike one with nothing to
            // hear, which gives zero-valued frames: only the first is the permission (`audio::health::SystemSide`).
            if with_tap && system.is_empty() {
                tap_empty.fetch_add(1, Ordering::Relaxed);
            }
            hears.0.block(&mic);
            hears.1.block(&system);
            let ts_ns = unsafe { AudioConvertHostTimeToNanos(time.mHostTime) };
            let _ = raw_tx.send(RawPacket { mic, system, ts_ns });
        },
    );
    let queue = DispatchQueue::new("com.echoledger.audio.io", None);
    let mut proc_id: AudioDeviceIOProcID = None;
    let status = unsafe { AudioDeviceCreateIOProcIDWithBlock(NonNull::from(&mut proc_id), aggregate, Some(&queue), RcBlock::as_ptr(&block)) };
    if status != 0 {
        unsafe {
            AudioHardwareDestroyAggregateDevice(aggregate);
            if with_tap {
                AudioHardwareDestroyProcessTap(tap);
            }
        }
        return Err(CaptureError::Device(format!("IOProc (OSStatus {status})")));
    }

    let want_mic = streams.mic && has_mic;
    let want_system = streams.system && with_tap;
    let finish = Arc::new(AtomicBool::new(false));
    let finishing = finish.clone();
    let (recorder, waiting) = channel::<Sender<AudioChunk>>();
    let worker = std::thread::Builder::new()
        .name("el-audio-mac".into())
        .spawn(move || {
            // An error: it never took over, and the running stream has all of this.
            let Ok(tx) = waiting.recv() else { return };
            let mut mic_rs = Resampler::new(device_rate, TARGET_RATE);
            let mut sys_rs = Resampler::new(device_rate, TARGET_RATE);
            loop {
                // The sender lives in the IOProc's block, which Core Audio may hold on to: the flag ends this.
                let packet = match raw_rx.recv_timeout(Duration::from_millis(100)) {
                    Ok(packet) => packet,
                    Err(RecvTimeoutError::Timeout) if finishing.load(Ordering::SeqCst) => break,
                    Err(RecvTimeoutError::Timeout) => continue,
                    Err(RecvTimeoutError::Disconnected) => break,
                };
                if want_mic && !packet.mic.is_empty() {
                    let samples = mic_rs.process(&packet.mic);
                    if tx.send(AudioChunk { channel: Channel::Mic, samples, ts_ns: Some(packet.ts_ns), discontinuity: false }).is_err() {
                        break;
                    }
                }
                if want_system && !packet.system.is_empty() {
                    let samples = sys_rs.process(&packet.system);
                    if tx.send(AudioChunk { channel: Channel::System, samples, ts_ns: Some(packet.ts_ns), discontinuity: false }).is_err() {
                        break;
                    }
                }
            }
        })
        .map_err(|e| {
            unsafe {
                AudioDeviceDestroyIOProcID(aggregate, proc_id);
                AudioHardwareDestroyAggregateDevice(aggregate);
                if with_tap {
                    AudioHardwareDestroyProcessTap(tap);
                }
            }
            CaptureError::Device(e.to_string())
        })?;

    // The first start triggers the one-time "System Audio Recording" prompt (tie to a user action).
    let status = unsafe { AudioDeviceStart(aggregate, proc_id) };
    let stream = Stream { aggregate, tap, proc_id, block: Some(block), _queue: queue, worker: Some(worker), finish, recorder: Some(recorder), stops, heard, packets, device_rate, opened_at, _hears_us: hears_us };
    if status != 0 {
        drop(stream);
        return Err(CaptureError::Permission(format!("start capture (OSStatus {status})")));
    }
    Ok(stream)
}

/// Teardown order from Apple's sample / AudioCap: stop → destroy IOProc → destroy aggregate → destroy tap. Then the
/// worker writes what is queued and ends (every captured packet is in the recorder's channel when this returns).
///
/// A `Drop`, so that a second stream which nobody needs any more closes wherever it is, also on its way between threads.
impl Drop for Stream {
    fn drop(&mut self) {
        unsafe {
            AudioDeviceStop(self.aggregate, self.proc_id);
            AudioDeviceDestroyIOProcID(self.aggregate, self.proc_id);
            AudioHardwareDestroyAggregateDevice(self.aggregate);
            if self.tap != 0 {
                AudioHardwareDestroyProcessTap(self.tap);
            }
        }
        drop(self.block.take());
        drop(self.recorder.take());
        self.finish.store(true, Ordering::SeqCst);
        if let Some(worker) = self.worker.take() {
            let _ = worker.join();
        }
    }
}

impl CaptureBackend for MacBackend {
    fn kind(&self) -> BackendKind {
        BackendKind::CoreAudioTap
    }

    fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        if let Some(watcher) = self.watcher.take() {
            let _ = watcher.join();
        }
    }

    fn take_notices(&mut self) -> Vec<DeviceNotice> {
        self.log.take()
    }

    fn system_failure(&self) -> Option<String> {
        self.system_failure.lock().unwrap_or_else(|p| p.into_inner()).clone()
    }

    fn retry_system(&mut self) -> bool {
        self.retry.store(true, Ordering::SeqCst);
        true
    }

    fn system_empty_buffers(&self) -> u64 {
        self.tap_empty.load(Ordering::Relaxed)
    }
}

impl Drop for MacBackend {
    fn drop(&mut self) {
        self.stop();
    }
}

/// One Core Audio process object (macOS 14.4+): who it is and whether it runs audio input / output.
struct AudioProcess {
    pid: u32,
    bundle: String,
    input: bool,
    output: bool,
}

/// Every process object Core Audio knows (`kAudioHardwarePropertyProcessObjectList`) with
/// `kAudioProcessPropertyPID`, `kAudioProcessPropertyBundleID`, `kAudioProcessPropertyIsRunningInput` and
/// `kAudioProcessPropertyIsRunningOutput` (objc2-core-audio-0.3.2 `src/generated/AudioHardware.rs` lines 1082,
/// 1758-1768). Polled; property listeners are unreliable for other processes. None read (Core Audio did not answer):
/// an empty list.
fn audio_processes() -> Vec<AudioProcess> {
    read_audio_processes().unwrap_or_default()
}

/// Whether an app other than EchoLedger runs audio output now (`kAudioProcessPropertyIsRunningOutput`; EchoLedger's web
/// view's sounds are its own). Reads the process list and each one's pid and is-running-output only (no bundle names),
/// stopping at the first that plays;
/// callers ask it at most every 5 s (`audio::health::PlayingCache`). False when Core Audio does not answer.
pub fn others_playing() -> bool {
    let own = std::process::id();
    // SAFETY: Core Audio's property reads on its own objects, into buffers of the sizes it gives.
    unsafe {
        let system_object = kAudioObjectSystemObject as AudioObjectID;
        let addr = address(kAudioHardwarePropertyProcessObjectList, kAudioObjectPropertyScopeGlobal);
        let mut size: u32 = 0;
        if AudioObjectGetPropertyDataSize(system_object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size)) != 0 {
            return false;
        }
        let count = size as usize / std::mem::size_of::<AudioObjectID>();
        if count == 0 {
            return false;
        }
        let mut ids = vec![0 as AudioObjectID; count];
        if AudioObjectGetPropertyData(system_object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::new_unchecked(ids.as_mut_ptr().cast())) != 0 {
            return false;
        }
        ids.into_iter().any(|id| {
            get_u32(id, kAudioProcessPropertyIsRunningOutput, kAudioObjectPropertyScopeGlobal, None) == Some(1)
                && get_u32(id, kAudioProcessPropertyPID, kAudioObjectPropertyScopeGlobal, None).is_some_and(|pid| pid != own && responsible_for(pid) != Some(own))
        })
    }
}

/// What the person reads when Core Audio could not be asked (its status code goes to the log only).
const NOT_ANSWERED: &str = "macOS did not answer";

/// The same, saying when Core Audio could not be asked: an empty list then is not "nothing plays".
fn read_audio_processes() -> Result<Vec<AudioProcess>, String> {
    let mut out = Vec::new();
    unsafe {
        let system_object = kAudioObjectSystemObject as AudioObjectID;
        let addr = address(kAudioHardwarePropertyProcessObjectList, kAudioObjectPropertyScopeGlobal);
        let mut size: u32 = 0;
        let status = AudioObjectGetPropertyDataSize(system_object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size));
        if status != 0 {
            eprintln!("[echoledger] Core Audio's process list: size error {status}");
            return Err(NOT_ANSWERED.into());
        }
        let count = size as usize / std::mem::size_of::<AudioObjectID>();
        let mut ids = vec![0 as AudioObjectID; count];
        if count == 0 {
            return Ok(out);
        }
        let status = AudioObjectGetPropertyData(system_object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::new_unchecked(ids.as_mut_ptr().cast()));
        if status != 0 {
            eprintln!("[echoledger] Core Audio's process list: data error {status}");
            return Err(NOT_ANSWERED.into());
        }
        for id in ids {
            let Some(pid) = get_u32(id, kAudioProcessPropertyPID, kAudioObjectPropertyScopeGlobal, None) else { continue };
            let input = get_u32(id, kAudioProcessPropertyIsRunningInput, kAudioObjectPropertyScopeGlobal, None) == Some(1);
            let output = get_u32(id, kAudioProcessPropertyIsRunningOutput, kAudioObjectPropertyScopeGlobal, None) == Some(1);
            let baddr = address(kAudioProcessPropertyBundleID, kAudioObjectPropertyScopeGlobal);
            let mut bundle: *const CFString = std::ptr::null();
            let mut bsize = std::mem::size_of::<*const CFString>() as u32;
            let bundle = if AudioObjectGetPropertyData(id, NonNull::from(&baddr), 0, std::ptr::null(), NonNull::from(&mut bsize), NonNull::from(&mut bundle).cast()) == 0
                && !bundle.is_null()
            {
                // The getter follows the Create rule: we own the returned CFString.
                let owned: CFRetained<CFString> = CFRetained::from_raw(NonNull::new_unchecked(bundle as *mut CFString));
                owned.to_string()
            } else {
                String::new()
            };
            out.push(AudioProcess { pid, bundle, input, output });
        }
    }
    Ok(out)
}

/// Whether the output device may be the clock of Live Translate's aggregate device (pure): only one that records
/// nothing (no input streams). A headset's microphone in the aggregate would turn on, and Live Translate never listens
/// to a microphone.
pub fn output_may_clock(output_input_streams: usize) -> bool {
    output_input_streams == 0
}

/// Live Translate on the Mac (14.2+): hears only the processes `pids` (one app's), through a private Core Audio
/// process tap mixed down to mono, in a private aggregate device with nothing else in it. Hands `on_samples` 16 kHz
/// mono blocks until `stop`, like Windows' `app_loopback`. The app's sound still plays as usual (the tap does not mute
/// it). Tears down in Apple's order: stop, IOProc, aggregate, tap.
/// NOT VERIFIED ON HARDWARE: the device session (DEVICE_BATCHES: Chrome, Zoom, a game; Safari is not listed) checks it.
pub fn app_tap(pids: &[u32], stop: &AtomicBool, mut on_samples: impl FnMut(Vec<f32>)) -> Result<(), String> {
    let system_object = kAudioObjectSystemObject as AudioObjectID;
    let objects: Vec<u32> = pids
        .iter()
        .filter_map(|&pid| unsafe { get_u32(system_object, kAudioHardwarePropertyTranslatePIDToProcessObject, kAudioObjectPropertyScopeGlobal, Some(&(pid as i32))) })
        .filter(|&id| id != 0)
        .collect();
    if objects.is_empty() {
        return Err("This app stopped playing sound. Play something in it, then start Live Translate again.".into());
    }
    let numbers: Vec<_> = objects.into_iter().map(NSNumber::new_u32).collect();
    let included = NSArray::from_retained_slice(&numbers);
    let description = unsafe { CATapDescription::initMonoMixdownOfProcesses(CATapDescription::alloc(), &included) };
    unsafe { description.setPrivate(true) };
    let tap_uid = unsafe { description.UUID() }.UUIDString().to_string();
    let mut tap: AudioObjectID = 0;
    if unsafe { AudioHardwareCreateProcessTap(Some(&description), &mut tap) } != 0 {
        return Err("macOS did not let EchoLedger hear this app. Allow System Audio Recording for EchoLedger in System Settings › Privacy & Security.".into());
    }
    let aggregate = match unsafe { tap_aggregate(&tap_uid) } {
        Ok(aggregate) => aggregate,
        Err(e) => {
            unsafe { AudioHardwareDestroyProcessTap(tap) };
            return Err(e);
        }
    };
    let device_rate = unsafe { get_f64(aggregate, kAudioDevicePropertyNominalSampleRate) }.unwrap_or(48_000.0) as u32;

    let (raw_tx, raw_rx) = channel::<Vec<f32>>();
    let block = RcBlock::new(
        move |_now: NonNull<AudioTimeStamp>, input: NonNull<AudioBufferList>, _in_time: NonNull<AudioTimeStamp>, _out: NonNull<AudioBufferList>, _out_time: NonNull<AudioTimeStamp>| {
            let list = unsafe { input.as_ref() };
            let buffers = unsafe { std::slice::from_raw_parts(list.mBuffers.as_ptr(), list.mNumberBuffers as usize) };
            // The tap is the aggregate's last input stream (the only one, unless a silent output device clocks it).
            let Some(b) = buffers.last() else { return };
            if b.mData.is_null() || b.mNumberChannels == 0 {
                return;
            }
            let samples = unsafe { std::slice::from_raw_parts(b.mData as *const f32, b.mDataByteSize as usize / 4) };
            let _ = raw_tx.send(downmix_to_mono(samples, b.mNumberChannels as usize));
        },
    );
    let queue = DispatchQueue::new("com.echoledger.translate.io", None);
    let mut proc_id: AudioDeviceIOProcID = None;
    if unsafe { AudioDeviceCreateIOProcIDWithBlock(NonNull::from(&mut proc_id), aggregate, Some(&queue), RcBlock::as_ptr(&block)) } != 0 {
        unsafe {
            AudioHardwareDestroyAggregateDevice(aggregate);
            AudioHardwareDestroyProcessTap(tap);
        }
        return Err("Live Translate could not open this app's sound.".into());
    }
    let started = unsafe { AudioDeviceStart(aggregate, proc_id) } == 0;
    if started {
        let mut resampler = Resampler::new(device_rate, TARGET_RATE);
        while !stop.load(Ordering::SeqCst) {
            match raw_rx.recv_timeout(Duration::from_millis(100)) {
                Ok(samples) => on_samples(resampler.process(&samples)),
                Err(RecvTimeoutError::Timeout) => {}
                Err(RecvTimeoutError::Disconnected) => break,
            }
        }
    }
    unsafe {
        AudioDeviceStop(aggregate, proc_id);
        AudioDeviceDestroyIOProcID(aggregate, proc_id);
        AudioHardwareDestroyAggregateDevice(aggregate);
        AudioHardwareDestroyProcessTap(tap);
    }
    drop(block);
    if started { Ok(()) } else { Err("Live Translate could not start hearing this app.".into()) }
}

/// A private aggregate device holding only the tap `tap_uid`; if macOS wants a clock device, the default output device,
/// only when it records nothing ([`output_may_clock`]).
unsafe fn tap_aggregate(tap_uid: &str) -> Result<AudioObjectID, String> {
    let yes: &CFType = CFBoolean::new(true);
    let no: &CFType = CFBoolean::new(false);
    let tap_entry = CFDictionary::<CFString, CFType>::from_slices(
        &[&*cfstr(kAudioSubTapUIDKey), &*cfstr(kAudioSubTapDriftCompensationKey)],
        &[&*CFString::from_str(tap_uid), no],
    );
    let tap_array = CFArray::from_objects(&[&*tap_entry]);
    let name = CFString::from_str(&format!("{AGGREGATE_PREFIX}translate-{}", std::process::id()));
    let create = |clock: Option<&str>| -> Result<AudioObjectID, i32> {
        let uid_value = CFString::from_str(&uuid::Uuid::new_v4().to_string());
        let mut keys = vec![
            cfstr(kAudioAggregateDeviceUIDKey),
            cfstr(kAudioAggregateDeviceNameKey),
            cfstr(kAudioAggregateDeviceIsPrivateKey),
            cfstr(kAudioAggregateDeviceIsStackedKey),
            cfstr(kAudioAggregateDeviceTapAutoStartKey),
            cfstr(kAudioAggregateDeviceTapListKey),
        ];
        let mut values: Vec<&CFType> = vec![&uid_value, &name, yes, no, yes, tap_array.as_ref()];
        let clock_uid = clock.map(CFString::from_str);
        let sub = clock.map(|uid| CFDictionary::<CFString, CFType>::from_slices(&[&*cfstr(kAudioSubDeviceUIDKey)], &[&*CFString::from_str(uid)]));
        let sub_array = sub.as_ref().map(|d| CFArray::from_objects(&[&**d]));
        if let (Some(uid), Some(list)) = (clock_uid.as_ref(), sub_array.as_ref()) {
            keys.push(cfstr(kAudioAggregateDeviceMainSubDeviceKey));
            values.push(uid);
            keys.push(cfstr(kAudioAggregateDeviceSubDeviceListKey));
            values.push(list.as_ref());
        }
        let key_refs: Vec<&CFString> = keys.iter().map(|k| &**k).collect();
        let dictionary = CFDictionary::<CFString, CFType>::from_slices(&key_refs, &values);
        let mut aggregate: AudioObjectID = 0;
        match unsafe { AudioHardwareCreateAggregateDevice(dictionary.as_opaque(), NonNull::from(&mut aggregate)) } {
            0 => Ok(aggregate),
            status => Err(status),
        }
    };
    match create(None) {
        Ok(aggregate) => Ok(aggregate),
        Err(status) => {
            let system_object = kAudioObjectSystemObject as AudioObjectID;
            let output = unsafe { get_u32(system_object, kAudioHardwarePropertyDefaultOutputDevice, kAudioObjectPropertyScopeGlobal, None) };
            let silent_output = output.filter(|&device| output_may_clock(unsafe { input_stream_channels(device) }.len())).and_then(|device| unsafe { device_uid(device) });
            match silent_output {
                Some(uid) => create(Some(&uid)).map_err(|status| format!("Live Translate could not open this app's sound (OSStatus {status}).")),
                None => Err(format!("Live Translate could not open this app's sound (OSStatus {status}).")),
            }
        }
    }
}

/// Live Translate (macOS 14.2+): the apps playing sound now, with their processes (`translate::players`).
fn playing() -> Result<Vec<crate::translate::players::PlayingApp>, String> {
    use crate::translate::players::{Player, group};
    let processes: Vec<Player> = read_audio_processes()?.into_iter().map(|p| Player { pid: p.pid, bundle: p.bundle, output: p.output }).collect();
    Ok(group(&processes, std::process::id()))
}

/// The apps playing sound now, each by the name macOS gives it (its running name, else a known one or its bundle id);
/// an error when Core Audio could not be asked (never said as "nothing plays").
pub fn playing_apps() -> Result<Vec<(u32, String)>, String> {
    Ok(playing()?.into_iter().map(|app| (app.root, app_name(&app.bundle))).collect())
}

/// The processes of the app `pid` stands for that play sound now; none when it stopped playing.
pub fn playing_pids(pid: u32) -> Option<Vec<u32>> {
    crate::translate::players::pids_of(&playing().ok()?, pid)
}

fn app_name(bundle: &str) -> String {
    app_display_name(bundle).unwrap_or_else(|| crate::translate::players::fallback_name(bundle))
}

/// The path of a process's program file (`proc_pidpath`, public in libproc); none when the system doesn't say. Read for
/// the name of a process with no bundle id (`detect::names::program_name`); the path itself is never shown or kept.
pub fn process_path(pid: u32) -> Option<String> {
    let mut buffer = vec![0u8; libc::PROC_PIDPATHINFO_MAXSIZE as usize];
    // SAFETY: the buffer holds PROC_PIDPATHINFO_MAXSIZE bytes, as the call asks; it writes at most that many and answers
    // how many it wrote (0 or less when it could not).
    let length = unsafe { libc::proc_pidpath(pid as libc::c_int, buffer.as_mut_ptr().cast(), buffer.len() as u32) };
    let length = usize::try_from(length).ok().filter(|n| *n > 0 && *n <= buffer.len())?;
    Some(String::from_utf8_lossy(&buffer[..length]).into_owned())
}

/// The name macOS shows for a running app (its bundle's display name, in the person's language); none when no app with
/// that bundle id runs.
pub fn app_display_name(bundle: &str) -> Option<String> {
    use objc2_app_kit::NSRunningApplication;
    let id = objc2_foundation::NSString::from_str(bundle);
    let running = NSRunningApplication::runningApplicationsWithBundleIdentifier(&id);
    running.iter().find_map(|app| app.localizedName()).map(|name| name.to_string()).filter(|name| !name.trim().is_empty())
}

/// The apps running now, each by its name and its bundle id (the clash check of the call's keys): from the system's list
/// of running apps, which needs no Screen Recording permission.
pub fn running_app_names() -> Vec<String> {
    use objc2_app_kit::NSWorkspace;
    let mut names = Vec::new();
    for app in NSWorkspace::sharedWorkspace().runningApplications().iter() {
        if let Some(name) = app.localizedName() {
            names.push(name.to_string());
        }
        if let Some(bundle) = app.bundleIdentifier() {
            names.push(bundle.to_string());
        }
    }
    names
}

/// The app a process works for, as macOS says it (the process responsible for it: Safari for the WebKit process that
/// holds its tab's microphone), by its bundle id and name; none when the system doesn't say.
pub fn responsible_app(pid: u32) -> Option<(String, String)> {
    use objc2::rc::Retained;
    use objc2::{ClassType, msg_send};
    use objc2_app_kit::NSRunningApplication;
    let owner = responsible_for(pid).filter(|owner| *owner != pid)?;
    // SAFETY: +[NSRunningApplication runningApplicationWithProcessIdentifier:] takes a pid_t (int) and answers the app or nil.
    let app: Option<Retained<NSRunningApplication>> = unsafe { msg_send![NSRunningApplication::class(), runningApplicationWithProcessIdentifier: owner as i32] };
    let app = app?;
    let bundle = app.bundleIdentifier()?.to_string();
    let name = app.localizedName().map(|n| n.to_string()).unwrap_or_default();
    Some((bundle, name))
}

/// One read of a running browser's tabs through Apple Events (`osascript`, 1 s timeout), both looks: their hosts only,
/// whether a private window is open and whether a window shows a test page, never a private window's address. Needs
/// the Automation permission (`NSAppleEventsUsageDescription` in Info.plist); none when the script failed (not allowed,
/// too slow): not kept, and tried once more, then every 15 s ([`crate::detect::prompt::TabReads::get`]).
fn tab_read(application: &str, safari: bool) -> Option<crate::detect::prompt::TabRead> {
    read_tabs(application, safari, std::time::Duration::from_secs(1))
}

fn read_tabs(application: &str, safari: bool, wait: std::time::Duration) -> Option<crate::detect::prompt::TabRead> {
    let patterns = crate::detect::prompt::test_page_patterns(&crate::detect::web_calls::now());
    let out = run_tab_script(&tab_script(application, safari, &patterns), wait)?;
    crate::detect::prompt::tab_read_from(&out, counts_private(application, safari))
}

/// The tab reads kept for the browsers holding the microphone (the prompt's second look).
fn tab_reads() -> std::sync::MutexGuard<'static, crate::detect::prompt::TabReads> {
    static READS: std::sync::OnceLock<std::sync::Mutex<crate::detect::prompt::TabReads>> = std::sync::OnceLock::new();
    READS.get_or_init(Default::default).lock().unwrap_or_else(|p| p.into_inner())
}

/// The "Record?" prompt names a browser's site for the first time (CA-A6): the Automation permission is asked (macOS's
/// own prompt, with Info.plist's reason, waiting up to 2 minutes for the person). The browser's tabs read ([`tab_read`])
/// when it was given; none when it was refused, or the browser can't report them.
pub fn ask_tab_urls(bundle_id: &str) -> Option<crate::detect::prompt::TabRead> {
    let (application, safari) = crate::detect::classify::browser_script(bundle_id)?;
    read_tabs(application, safari, std::time::Duration::from_secs(120))
}

/// Whether a browser says which of its windows are private (Chrome, Edge and Brave's `mode` "incognito"; Safari and Arc
/// don't).
pub fn counts_private(application: &str, safari: bool) -> bool {
    !safari && application != "Arc"
}

/// The script both looks read a browser's tabs with (pure). Where the browser can tell its private windows apart
/// (Chrome, Edge and Brave): the number of its private windows, the number of its windows (private ones too) whose tab
/// in front is on a test or exam page (`patterns`, [`crate::detect::prompt::test_page_patterns`]: tested inside the
/// script, so only a number comes back), then the tab in front of each other window. Safari and Arc can't tell: every
/// window's tab, hosts only kept of it.
pub fn tab_script(application: &str, safari: bool, patterns: &[String]) -> String {
    if !counts_private(application, safari) {
        let tab = if safari { "current tab" } else { "active tab" };
        return format!("tell application \"{application}\" to get URL of {tab} of every window");
    }
    let test = if patterns.is_empty() { "false".to_string() } else { patterns.iter().map(|p| format!("u contains \"{p}\"")).collect::<Vec<_>>().join(" or ") };
    [
        format!("tell application \"{application}\""),
        "set p to count of (every window whose mode is \"incognito\")".into(),
        "set t to 0".into(),
        "repeat with w in every window".into(),
        "try".into(),
        "set u to URL of active tab of w".into(),
        format!("if {test} then set t to t + 1"),
        "end try".into(),
        "end repeat".into(),
        "return {p, t} & (URL of active tab of (every window whose mode is not \"incognito\"))".into(),
        "end tell".into(),
    ]
    .join("\n")
}

/// Runs a tab script: its output, or none when it failed (not allowed) or took longer than `wait`.
fn run_tab_script(script: &str, wait: std::time::Duration) -> Option<String> {
    use std::io::Read;
    use std::process::{Command, Stdio};
    use std::time::{Duration, Instant};

    let mut child = Command::new("/usr/bin/osascript").arg("-e").arg(script).stdout(Stdio::piped()).stderr(Stdio::null()).spawn().ok()?;
    let deadline = Instant::now() + wait;
    loop {
        match child.try_wait() {
            Ok(Some(status)) if status.success() => break,
            Ok(None) if Instant::now() < deadline => std::thread::sleep(Duration::from_millis(20)),
            Ok(Some(_)) => return None,
            _ => {
                let _ = child.kill();
                let _ = child.wait();
                return None;
            }
        }
    }
    let mut text = String::new();
    if let Some(mut stdout) = child.stdout.take() {
        let _ = stdout.read_to_string(&mut text);
    }
    Some(text)
}

/// The processes macOS says EchoLedger is responsible for are its own (its web view's GPU, content and network
/// processes): `responsibility_get_pid_responsible_for_pid` in libSystem, looked up once; none when this macOS has no such call.
fn responsible_for(pid: u32) -> Option<u32> {
    use std::ffi::{c_char, c_int, c_void};
    use std::sync::OnceLock;
    unsafe extern "C" {
        fn dlsym(handle: *mut c_void, symbol: *const c_char) -> *mut c_void;
    }
    const RTLD_DEFAULT: *mut c_void = -2isize as *mut c_void;
    type Responsible = unsafe extern "C" fn(c_int) -> c_int;
    static CALL: OnceLock<Option<usize>> = OnceLock::new();
    // SAFETY: looks up a symbol by name among the loaded libraries; a missing one is a null pointer.
    let address: Option<usize> = *CALL.get_or_init(|| {
        let symbol = unsafe { dlsym(RTLD_DEFAULT, c"responsibility_get_pid_responsible_for_pid".as_ptr()) };
        (!symbol.is_null()).then_some(symbol as usize)
    });
    let address = address?;
    // SAFETY: the symbol has this signature (pid) → pid, and answers -1 for a pid it doesn't know.
    let call = unsafe { std::mem::transmute::<usize, Responsible>(address) };
    let answer = unsafe { call(pid as c_int) };
    (answer > 0).then_some(answer as u32)
}

/// A process's parents, its own parent first, up to launchd (`proc_pidinfo`, public in libproc); empty when unknown.
fn ancestors(pid: u32) -> Vec<u32> {
    use std::ffi::{c_char, c_int, c_void};
    #[repr(C)]
    struct ShortInfo {
        pid: u32,
        ppid: u32,
        pgid: u32,
        status: u32,
        comm: [c_char; 16],
        flags: u32,
        uid: u32,
        gid: u32,
        ruid: u32,
        rgid: u32,
        svuid: u32,
        svgid: u32,
        rfu: u32,
    }
    unsafe extern "C" {
        fn proc_pidinfo(pid: c_int, flavor: c_int, arg: u64, buffer: *mut c_void, size: c_int) -> c_int;
    }
    const PROC_PIDT_SHORTBSDINFO: c_int = 13;
    let mut out = Vec::new();
    let mut at = pid;
    while out.len() < 32 {
        // SAFETY: proc_pidinfo writes at most `size` bytes into the zeroed struct it was given.
        let mut info: ShortInfo = unsafe { std::mem::zeroed() };
        let size = std::mem::size_of::<ShortInfo>() as c_int;
        let wrote = unsafe { proc_pidinfo(at as c_int, PROC_PIDT_SHORTBSDINFO, 0, (&mut info as *mut ShortInfo).cast(), size) };
        if wrote != size || info.ppid == 0 || info.ppid == at {
            break;
        }
        out.push(info.ppid);
        if info.ppid == 1 {
            break;
        }
        at = info.ppid;
    }
    out
}

/// Whether a process Core Audio lists is EchoLedger's own (`detect::own::is_own`).
fn own_process(p: &AudioProcess, own: u32) -> bool {
    crate::detect::own::is_own(p.pid, &p.bundle, own, responsible_for(p.pid), &ancestors(p.pid))
}

/// The applications that hold a microphone, grouped with their helper processes by bundle id, each with whether
/// it also plays audio; EchoLedger's own processes, its web view's included, are left out (`detect::own`). Tab URLs are
/// read only when `read_urls` (Settings → browser automation) is on, and only for a browser holding the microphone.
/// NOT VERIFIED ON HARDWARE: docs/MANUAL_QA.md lists the check.
pub fn observe_trees(read_urls: bool, name_web_pages: bool) -> Vec<crate::detect::decide::TreeAudio> {
    use crate::detect::classify::{browser_script, is_browser_bundle};
    use crate::detect::own::{AudioUse, trees};

    let own = std::process::id();
    let processes = audio_processes();
    if !processes.iter().any(|p| p.input && p.pid != own) {
        // Nothing holds the microphone: a browser that takes it again is read again, never its old site.
        tab_reads().clear();
        return Vec::new();
    }
    let active: Vec<&AudioProcess> = processes.iter().filter(|p| p.input || p.output).collect();
    let mine: Vec<u32> = active.iter().filter(|p| own_process(p, own)).map(|p| p.pid).collect();
    let uses: Vec<AudioUse> = active.iter().map(|p| AudioUse { pid: p.pid, bundle: p.bundle.clone(), input: p.input, output: p.output }).collect();
    let mut out = trees(&uses, |u| mine.contains(&u.pid));
    // The prompt's second look: a Safari tab's microphone is held by WebKit's shared process, named by the app macOS says
    // it works for.
    if name_web_pages {
        out = crate::detect::prompt::name_web_processes(out, |pid| responsible_app(pid).map(|(bundle, _)| bundle));
    }
    if read_urls && name_web_pages {
        // The prompt's second look: only a browser using the microphone, never one that only plays sound; its hosts
        // only, none while a private window is open; read again at most every 15 s; a failed read once more at the
        // next look, then every 15 s.
        static START: std::sync::OnceLock<std::time::Instant> = std::sync::OnceLock::new();
        let now = START.get_or_init(std::time::Instant::now).elapsed().as_millis() as u64;
        let mut reads = tab_reads();
        let holding: Vec<String> = out.iter().filter(|t| t.capture_active && is_browser_bundle(&t.name)).map(|t| t.name.clone()).collect();
        reads.keep_only(&holding.iter().map(String::as_str).collect::<Vec<_>>());
        for tree in out.iter_mut().filter(|t| t.capture_active && is_browser_bundle(&t.name)) {
            if let Some((application, safari)) = browser_script(&tree.name) {
                reads.get(&tree.name, now, || tab_read(application, safari)).apply(tree);
            }
        }
    } else {
        tab_reads().clear();
        if read_urls {
            // The first look: a browser using the microphone, its tabs at each look as before (nothing kept), by the same
            // script: never a private window's address, and none named while one is open.
            for tree in out.iter_mut().filter(|t| t.capture_active && is_browser_bundle(&t.name)) {
                if let Some((application, safari)) = browser_script(&tree.name) {
                    tab_read(application, safari).unwrap_or_default().apply(tree);
                }
            }
        }
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn our_own_sound_is_left_out_only_while_no_open_tap_hears_us() {
        assert!(own_sound_left_out(), "nothing records");
        let (first, second) = (HearsUs::new(), HearsUs::new());
        assert!(!own_sound_left_out());
        drop(first);
        assert!(!own_sound_left_out(), "the other stream's tap still hears us");
        drop(second);
        assert!(own_sound_left_out());
        // Counted before the tap is made, kept by its stream, given back once the stream is closed: right for each stream a
        // device change opens.
        let code = include_str!("macos.rs");
        let open = &code[code.find("unsafe fn open_stream(").unwrap()..];
        let counted = open.find("let hears_us = (with_tap && own.is_none()).then(HearsUs::new);").unwrap();
        assert!(counted < open.find("AudioHardwareCreateProcessTap(").unwrap());
        assert!(open[..open.find("\n}\n").unwrap()].contains("_hears_us: hears_us }"));
    }

    #[test]
    fn the_output_s_type_reads_core_audio_s_own_codes() {
        use super::super::{OutputForm, form_of_mac_output};
        assert_eq!(form_of_mac_output(Some(kAudioDeviceTransportTypeBuiltIn), Some(u32::from_be_bytes(*b"hdpn"))), OutputForm::Headphones);
        for room in [kAudioDeviceTransportTypeHDMI, kAudioDeviceTransportTypeDisplayPort, kAudioDeviceTransportTypeAirPlay] {
            assert_eq!(form_of_mac_output(Some(room), None), OutputForm::Speakers);
        }
        for unknown in [kAudioDeviceTransportTypeBluetooth, kAudioDeviceTransportTypeBluetoothLE, kAudioDeviceTransportTypeUSB] {
            assert_eq!(form_of_mac_output(Some(unknown), None), OutputForm::Unknown);
        }
        assert_eq!(kAudioDevicePropertyDataSource, u32::from_be_bytes(*b"ssrc"));
    }

    #[test]
    fn echoledger_s_own_processes_are_read_from_the_system_and_left_out_of_call_detection() {
        // This test's process: macOS knows who is responsible for it, and its parent.
        assert!(responsible_for(std::process::id()).is_some());
        let parents = ancestors(std::process::id());
        assert!(parents.first().is_some_and(|p| *p > 0), "{parents:?}");
        let code = include_str!("macos.rs");
        let observe = &code[code.find("pub fn observe_trees(").unwrap()..];
        let observe = &observe[..observe.find("\n}\n").unwrap()];
        assert!(observe.contains("own_process(p, own)") && observe.contains("trees(&uses, |u| mine.contains(&u.pid))"), "{observe}");
    }

    #[test]
    fn a_private_window_s_tab_is_never_read_where_the_browser_can_tell() {
        let patterns = vec!["://hackerrank.com/".to_string(), ".hackerrank.com/".to_string()];
        // Chrome, Edge and Brave, both looks: two numbers, then the other windows' tabs; a private window's address is only
        // looked at inside the script, for a test site's words.
        for browser in ["Google Chrome", "Microsoft Edge", "Brave Browser"] {
            assert!(counts_private(browser, false));
            assert_eq!(
                tab_script(browser, false, &patterns),
                format!(
                    "tell application \"{browser}\"\nset p to count of (every window whose mode is \"incognito\")\nset t to 0\nrepeat with w in every window\ntry\nset u to URL of active tab of w\nif u contains \"://hackerrank.com/\" or u contains \".hackerrank.com/\" then set t to t + 1\nend try\nend repeat\nreturn {{p, t}} & (URL of active tab of (every window whose mode is not \"incognito\"))\nend tell"
                )
            );
        }
        // Safari and Arc can't tell: every window's tab, as before, and only hosts are kept of it.
        assert_eq!(tab_script("Safari", true, &patterns), r#"tell application "Safari" to get URL of current tab of every window"#);
        assert_eq!(tab_script("Arc", false, &patterns), r#"tell application "Arc" to get URL of active tab of every window"#);
        let safari = crate::detect::prompt::tab_read_from("https://meet.google.com/abc-defg?authuser=a@b.c, missing value, https://claude.ai/chat/1", false).unwrap();
        assert_eq!(safari.hosts, ["meet.google.com", "claude.ai"]);
        // The script runs in osascript as one piece (checked without any browser): its answer reads.
        let probe = "set p to 1\nset t to 0\nrepeat with u in {\"https://www.hackerrank.com/test/1\", missing value}\ntry\nset u to contents of u\nif u contains \".hackerrank.com/\" then set t to t + 1\nend try\nend repeat\nreturn {p, t} & {\"https://meet.google.com/x\"}";
        let out = run_tab_script(probe, std::time::Duration::from_secs(5)).expect("osascript runs");
        let read = crate::detect::prompt::tab_read_from(&out, true).unwrap();
        assert_eq!((read.private_open, read.test_open, read.hosts.clone()), (true, true, vec!["meet.google.com".to_string()]));
        // The second look reads at most every 15 s (never each second, the detection loop's), forgets every read once
        // nothing holds the microphone, and the first look keeps nothing.
        let code = include_str!("macos.rs");
        let observe = &code[code.find("pub fn observe_trees(").unwrap()..];
        let (second, first) = observe.split_once("} else {").unwrap();
        assert!(second.contains("if read_urls && name_web_pages") && second.contains("reads.get(&tree.name, now, || tab_read(application, safari)).apply(tree);"));
        assert!(second.find("tab_reads().clear();\n        return Vec::new();").is_some(), "cleared before the early return");
        // The first look (ca_mic_prompt_v2 off): the same script, read at each look, nothing kept.
        assert!(first.trim_start().starts_with("tab_reads().clear();") && first.contains("tab_read(application, safari).unwrap_or_default().apply(tree);"));
    }

    #[test]
    fn the_microphone_is_found_among_the_aggregate_s_buffers() {
        // Speakers (no input streams) + built-in microphone + tap.
        assert_eq!(mic_buffer(2, 0, false, true), Some(0));
        // A USB headset as output, with its own microphone stream, and another microphone chosen: the headset's comes first.
        assert_eq!(mic_buffer(3, 1, false, true), Some(1));
        // The headset's microphone itself (the same device, listed once) + tap.
        assert_eq!(mic_buffer(2, 1, true, true), Some(0));
        // Only the tap: no microphone to read.
        assert_eq!(mic_buffer(1, 0, false, true), None);
        assert_eq!(mic_buffer(0, 0, false, true), None);
        // A microphone that did not make it into the aggregate is never read from the tap's buffer.
        assert_eq!(mic_buffer(1, 1, false, true), None);
        // A call whose tap could not open: the devices only, and the microphone is still read.
        assert_eq!(mic_buffer(1, 0, false, false), Some(0));
        assert_eq!(mic_buffer(2, 1, false, false), Some(1));
        assert_eq!(mic_buffer(0, 0, false, false), None);
    }

    #[test]
    fn live_translate_never_takes_a_device_that_records_as_its_clock() {
        assert!(output_may_clock(0), "speakers: they record nothing");
        assert!(!output_may_clock(1), "AirPods or a headset: their microphone would turn on");
    }

    #[test]
    fn a_headset_used_for_both_is_one_sub_device() {
        assert_eq!(subdevice_uids("airpods", Some("airpods")), ["airpods"]);
        assert_eq!(subdevice_uids("speakers", Some("usb-mic")), ["speakers", "usb-mic"]);
        assert_eq!(subdevice_uids("speakers", None), ["speakers"]);
    }
}
