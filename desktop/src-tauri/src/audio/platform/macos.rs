//! macOS 14.4+ capture: a Core Audio process tap (all processes except EchoLedger) combined with the chosen
//! microphone (`inputDevice`, else the default input device) in one private aggregate device, read by a single IOProc so mic and system audio share one
//! clock (docs/research/desktop-audio-native.md §3). A device that changes or goes during a recording closes the stream
//! and opens another on the new devices (`audio::devices`).
//!
//! NOT VERIFIED ON HARDWARE (the tests never open a real tap): the input-buffer → channel mapping below assumes the
//! sub-device streams come in list order and precede the tap's (`mic_buffer`). docs/MANUAL_QA.md lists the check.
//!
//! A microphone that is itself put together from others (a combined device of Audio MIDI Setup) is not taken into ours by macOS:
//! its parts are ([`Combined`]).

use std::ffi::c_void;
use std::ptr::NonNull;
use std::sync::{Arc, OnceLock};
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
use crate::audio::devices::{CaptureHost, DeviceLog, DeviceNotice, Route, Supervisor, watch};
use crate::audio::dsp::{Resampler, TimedResampler, downmix_to_mono};
use crate::audio::in_time::{Asked, CLOSES_WITHIN, Came, Door, OPENINGS, OPENS_WITHIN, ends_within};
use crate::audio::missing_sound::{self, Hole};
use crate::audio::sound_stops::{Counted, Counts, breaks_taps};
use crate::audio::types::{AudioChunk, BackendKind, CaptureError, Channel, NOT_YET, TARGET_RATE};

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
    /// Gives the worker the recording to write to ([`Stream::records`]). Until then it writes nothing, and what comes waits for it: an
    /// opening that comes back when its recording is over has never had one.
    recording: Option<Sender<Sender<AudioChunk>>>,
    /// IOProc calls so far: a device that dies without telling anyone stops counting.
    packets: Arc<AtomicU64>,
    /// Only on a macOS where a stop of the system's sound breaks a tap.
    counts: Option<Arc<Counts>>,
    /// When its opening began, for [`super::tap_held_back`]; none after a stop of the system's sound, which says nothing about the tap.
    opened_at: Option<Instant>,
    /// The rate the worker's resamplers were made for.
    device_rate: u32,
    /// Set while this stream's tap takes in our own sound too ([`own_sound_left_out`]).
    _hears_us: Option<HearsUs>,
    /// Its microphone, when that is a combined one.
    taken_apart: Option<TakenApart>,
}

// SAFETY: the Core Audio objects are plain ids, usable from any thread; the block and queue are only kept alive here.
unsafe impl Send for Stream {}

impl Stream {
    /// From here on its sound goes to this recording, with what it brought since it started.
    fn records(&mut self, tx: Sender<AudioChunk>) {
        if let Some(recording) = self.recording.take() {
            let _ = recording.send(tx);
        }
    }
}

/// The capture of one recording: keeps a [`Stream`] open on the right devices until it is stopped (`devices.rs`).
pub struct MacBackend {
    stop: Arc<AtomicBool>,
    log: DeviceLog,
    /// The holes of the other side that nobody has asked for yet.
    missing: Arc<std::sync::Mutex<Vec<Hole>>>,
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
    unsafe { device_list(kAudioObjectSystemObject as AudioObjectID, kAudioHardwarePropertyDevices) }
}

/// The devices that this property of `object` lists.
unsafe fn device_list(object: AudioObjectID, selector: AudioObjectPropertySelector) -> Vec<AudioObjectID> {
    let addr = address(selector, kAudioObjectPropertyScopeGlobal);
    let mut size: u32 = 0;
    if unsafe { AudioObjectGetPropertyDataSize(object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size)) } != 0 || size == 0 {
        return Vec::new();
    }
    let mut ids: Vec<AudioObjectID> = vec![0; size as usize / std::mem::size_of::<AudioObjectID>()];
    let status = unsafe {
        AudioObjectGetPropertyData(object, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::new_unchecked(ids.as_mut_ptr().cast()))
    };
    if status != 0 {
        return Vec::new();
    }
    // There may be fewer by now than it said first.
    ids.truncate(size as usize / std::mem::size_of::<AudioObjectID>());
    ids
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

/// The sub-devices of the aggregate (pure): the output first, the microphone after it when it is another device, or each part of a
/// combined one. None stands there twice.
pub fn subdevice_uids<'a>(output: &'a str, mics: impl IntoIterator<Item = &'a str>) -> Vec<&'a str> {
    let mut uids = vec![output];
    for mic in mics {
        if !uids.contains(&mic) {
            uids.push(mic);
        }
    }
    uids
}

/// Which input buffers of the aggregate are the microphone's, where [`mic_buffer`] cannot say it (pure): each part of a combined
/// microphone, in the first buffer of its device, like any microphone.
#[derive(Clone, Debug, PartialEq, Eq)]
struct Places {
    /// A combined microphone is only here. An ordinary one is only here where [`mic_buffer`] finds none.
    combined: bool,
    /// For so many buffers, the tap's with them, these ones. With any other number a device came or went, and nobody knows which buffer
    /// is whose: the computer's sound is never taken for the person's voice.
    at: Vec<(usize, Vec<usize>)>,
}

impl Places {
    /// `lists`: the sub-devices in list order, each with its input streams, first as they were asked for, then as macOS took them. Every
    /// block is laid beside them by itself: what macOS says of a device it has just made may not be all of it yet.
    fn of(lists: &[Vec<(String, usize)>], mics: &[String], tap: bool, combined: bool) -> Self {
        let places = |subs: &Vec<(String, usize)>| {
            let (mut at, mut next) = (Vec::new(), 0);
            for (uid, streams) in subs {
                if *streams > 0 && mics.contains(uid) {
                    at.push(next);
                }
                next += streams;
            }
            (next + usize::from(tap), at)
        };
        Self { combined, at: lists.iter().map(places).collect() }
    }

    fn among(&self, buffers: usize) -> &[usize] {
        self.at.iter().find(|(all, _)| *all == buffers).map_or(&[], |(_, at)| at)
    }
}

/// The parts of a combined microphone as one voice (pure): added up, as long as the longest one. One alone stays as it is.
fn mixed(mut parts: impl Iterator<Item = Vec<f32>>) -> Vec<f32> {
    let Some(mut all) = parts.next() else { return Vec::new() };
    let mut is_one = true;
    for part in parts {
        is_one = false;
        all.resize(all.len().max(part.len()), 0.0);
        for (sum, sample) in all.iter_mut().zip(part) {
            *sum += sample;
        }
    }
    if !is_one {
        all.iter_mut().for_each(|sample| *sample = never_cut(*sample));
    }
    all
}

/// A loud voice in two microphones is more than a file can hold. Its peaks are pressed together there, softly, and not cut off;
/// everything up to [`LOUD`] stays as it is.
fn never_cut(sample: f32) -> f32 {
    let over = sample.abs() - LOUD;
    if over <= 0.0 { sample } else { (LOUD + (1.0 - LOUD) * (over / (1.0 - LOUD)).tanh()).copysign(sample) }
}

const LOUD: f32 = 0.7;

unsafe fn transport(device: AudioObjectID) -> Option<u32> {
    unsafe { get_u32(device, kAudioDevicePropertyTransportType, kAudioObjectPropertyScopeGlobal, None) }
}

/// The devices that this one is put together from, as macOS runs them now, each with its input streams.
unsafe fn sub_devices(device: AudioObjectID) -> Vec<(String, usize)> {
    let subs = unsafe { device_list(device, kAudioAggregateDevicePropertyActiveSubDeviceList) };
    subs.into_iter().filter_map(|sub| unsafe { device_uid(sub) }.map(|uid| (uid, sub))).map(|(uid, sub)| {
        // The device itself, should this only be its place in the other one.
        let device = unsafe { device_with_uid(&uid) }.unwrap_or(sub);
        let streams = unsafe { input_stream_channels(device) }.len();
        (uid, streams)
    }).collect()
}

/// The devices that the person put into this one, also those that are not connected now. None: macOS does not say.
unsafe fn put_together_from(device: AudioObjectID) -> Option<Vec<String>> {
    let addr = address(kAudioAggregateDevicePropertyFullSubDeviceList, kAudioObjectPropertyScopeGlobal);
    let mut list: *const CFArray<CFString> = std::ptr::null();
    let mut size = std::mem::size_of::<*const CFArray<CFString>>() as u32;
    let status = unsafe {
        AudioObjectGetPropertyData(device, NonNull::from(&addr), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::from(&mut list).cast())
    };
    if status != 0 || list.is_null() {
        return None;
    }
    // The caller releases it, as with a name.
    let owned: CFRetained<CFArray<CFString>> = unsafe { CFRetained::from_raw(NonNull::new_unchecked(list.cast_mut())) };
    Some(owned.iter().map(|uid| uid.to_string()).collect())
}

/// A microphone that is put together from others (a combined, "aggregate" device of Audio MIDI Setup).
#[derive(Clone, Debug, PartialEq, Eq)]
struct Combined {
    id: String,
    /// Those of its devices that have a microphone. A program's device (a cable like BlackHole) is one of them only where the person put
    /// nothing but such devices together. Beside a real one it carries the computer's sound, and the other person's words would be
    /// written as our user's: also while the real one is pulled out.
    parts: Vec<String>,
}

impl Combined {
    /// None: an ordinary device, or none with this id.
    fn read(id: &str) -> Option<Self> {
        // SAFETY: plain property reads of the devices.
        unsafe {
            let device = device_with_uid(id)?;
            let is_combined = transport(device).is_some_and(is_put_together) || get_u32(device, kAudioObjectPropertyClass, kAudioObjectPropertyScopeGlobal, None) == Some(kAudioAggregateDeviceClassID);
            is_combined.then(|| Self::of(id, &sub_devices(device), put_together_from(device).as_deref(), |uid| device_with_uid(uid).and_then(|part| transport(part)) == Some(kAudioDeviceTransportTypeVirtual)))
        }
    }

    /// `subs` as [`sub_devices`] gives them, `all` as [`put_together_from`] does. One that is not connected is no program's for
    /// `is_a_program_s`: it, and a list that macOS does not give, may be a real microphone's. A cable that is connected and does not run
    /// in this device yet is still a cable.
    fn of(id: &str, subs: &[(String, usize)], all: Option<&[String]>, is_a_program_s: impl Fn(&str) -> bool) -> Self {
        let only_cables = subs.iter().all(|(uid, _)| is_a_program_s(uid)) && all.is_some_and(|all| all.iter().all(|uid| is_a_program_s(uid)));
        let parts = subs.iter().filter(|(uid, streams)| *streams > 0 && (only_cables || !is_a_program_s(uid))).map(|(uid, _)| uid.clone()).collect();
        Self { id: id.to_owned(), parts }
    }
}

fn is_put_together(transport: u32) -> bool {
    transport == kAudioDeviceTransportTypeAggregate || transport == AUTO_AGGREGATE
}

/// `kAudioDeviceTransportTypeAutoAggregate`, which the bindings call deprecated.
const AUTO_AGGREGATE: u32 = u32::from_be_bytes(*b"fgrp");

/// A combined microphone in an open stream.
struct TakenApart {
    mic: Combined,
    /// Whether a part of it was asked for at all. Whether macOS took one shows in the blocks.
    has_place: bool,
    /// The blocks that had sound of it, silence included.
    brought: Arc<AtomicU64>,
    /// The first look that saw blocks. Until then nothing is missing: macOS may take long to begin, or ask the person first.
    blocks_since: OnceLock<Instant>,
}

/// Blocks come, and none has anything of the combined microphone for so long: nothing will come.
const COMBINED_BRINGS_WITHIN: Duration = Duration::from_secs(2);

impl TakenApart {
    fn gives_nothing(&self, packets: u64, now: Instant) -> bool {
        if !self.has_place || packets == 0 {
            return !self.has_place;
        }
        let since = *self.blocks_since.get_or_init(|| now);
        packets >= 3 && self.brought.load(Ordering::Relaxed) == 0 && now.saturating_duration_since(since) >= COMBINED_BRINGS_WITHIN
    }
}

/// A connected microphone, as the choice of another one sees it.
struct Input {
    id: String,
    transport: Option<u32>,
    is_default: bool,
}

/// The microphone in place of a combined one that gives nothing (pure): the first of its own parts that is a real device, else the
/// default one, else the built-in one, else any. Never one that is no microphone but a program's (it gives silence, and nobody would
/// be told), and never somebody's telephone, which would only be woken.
fn another_microphone(inputs: &[Input], parts: &[String]) -> Option<String> {
    let rank = |input: &Input| {
        let part = parts.iter().position(|part| *part == input.id);
        let is = |kinds: &[u32]| input.transport.is_some_and(|kind| kinds.contains(&kind));
        if input.transport.is_some_and(is_put_together) || is(&[kAudioDeviceTransportTypeVirtual]) {
            None
        } else if part.is_some() {
            Some((0, part))
        } else if is(&[kAudioDeviceTransportTypeContinuityCaptureWired, kAudioDeviceTransportTypeContinuityCaptureWireless]) {
            None
        } else if input.is_default {
            Some((1, None))
        } else {
            Some((if is(&[kAudioDeviceTransportTypeBuiltIn]) { 2 } else { 3 }, None))
        }
    };
    inputs.iter().filter_map(|input| Some((rank(input)?, input))).min_by_key(|(rank, _)| *rank).map(|(_, input)| input.id.clone())
}

/// The microphone to open where `mic` is wanted: itself, but for a combined one that has no microphone in it, or that gave nothing
/// with the same parts (`gives_nothing`).
fn microphone_for(mic: String, gives_nothing: Option<&Combined>) -> String {
    let Some(combined) = Combined::read(&mic) else { return mic };
    if !combined.parts.is_empty() && gives_nothing != Some(&combined) {
        return mic;
    }
    let inputs: Vec<Input> = input_devices().into_iter().map(|input| Input { transport: unsafe { device_with_uid(&input.id).and_then(|device| transport(device)) }, is_default: input.is_default, id: input.id }).collect();
    another_microphone(&inputs, &combined.parts).unwrap_or(mic)
}

/// The news of a recording that begins with another microphone, because the wanted one is a combined device without any in it. A
/// chosen one that is not connected says nothing, as always.
fn begins_with_another(route: &Route) -> Option<DeviceNotice> {
    let mic = route.mic.as_ref()?;
    let wanted = Combined::read(&wanted_mic()?)?;
    let name = unsafe { device_with_uid(mic).and_then(|device| device_name(device)) };
    (wanted.parts.is_empty() && wanted.id != *mic).then_some(DeviceNotice::Moved { channel: Channel::Mic, name })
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
    door: Door<Stream>,
    /// The recording ends: nothing is waited for any more.
    stop: Arc<AtomicBool>,
    /// Why the stream open now has no system side (its tap could not open); the microphone records on.
    system_failure: Arc<std::sync::Mutex<Option<String>>>,
    /// A stream with the tap gave nothing at all (BA-01): the streams after it leave the tap out, until System Audio
    /// Recording is tried again.
    tap_held_back: bool,
    /// Why the tap could not open after a stop of the system's sound, and since when: not told yet.
    tap_failed: Option<(String, Instant)>,
    listener: Option<Listener>,
    /// Whether a listener is there: [`LISTENS`].
    listens: &'static AtomicBool,
    kept_away: KeptAway,
    /// The combined microphone that gave no sound: another one is taken for as long as it has the same parts.
    gives_nothing: Option<Combined>,
}

/// A listener that is wanted and cannot open, because one that nobody wants any more never came back from its opening. A broken
/// other side stays broken then, in the next recordings too, until it comes back or the app starts again. Said once in each of them.
#[derive(Default)]
struct KeptAway {
    since: Option<Instant>,
    said: bool,
}

/// Closing the one before takes a moment, and a slow one some seconds.
const KEPT_AWAY_FOR: Duration = Duration::from_secs(30);

impl KeptAway {
    /// One look, with whether another one keeps it away now. True: this has to be said.
    fn look(&mut self, is_kept_away: bool, now: Instant) -> bool {
        if !is_kept_away {
            self.since = None;
            return false;
        }
        let since = *self.since.get_or_insert(now);
        now.saturating_duration_since(since) >= KEPT_AWAY_FOR && !std::mem::replace(&mut self.said, true)
    }
}

/// A tap that could not open in the moment after a stop is no missing permission yet. It is told when it is away for so long.
const TAP_MAY_FAIL_FOR: Duration = Duration::from_secs(5);

/// There is one listener at most in the whole app, also when one hangs in its opening and the next recording begins.
static LISTENS: AtomicBool = AtomicBool::new(false);

/// A second tap in a device of its own, without a microphone: nobody keeps its sound, it is only counted, to tell a broken other
/// side from a person who says nothing (`sound_stops`). It opens, runs and closes in a thread of its own, and nobody waits for it.
struct Listener {
    number: u64,
    /// What it counts, once it is open.
    hears: Arc<OnceLock<Arc<Counts>>>,
    /// Dropped: it closes, and when it is still opening, its device never starts.
    _open: Sender<()>,
}

/// A Mac whose sound stops every second writes no more lines than this about its listeners. EchoLedger Test says it of each one that its
/// test counts: 24 rounds had 49.
const LISTENERS_SAID: u64 = if crate::package::TEST_APP { 200 } else { 20 };

/// Lives as long as a listener's thread.
struct Listens(&'static AtomicBool);

impl Drop for Listens {
    fn drop(&mut self) {
        self.0.store(false, Ordering::SeqCst);
    }
}

/// Only in EchoLedger Test, and only when its test asks: a listener that hangs in its opening, or needs five seconds for it.
fn pretend_slow(number: u64) {
    if !crate::package::TEST_APP {
        return;
    }
    let Ok(how) = std::env::var("ECHOLEDGER_TEST_LISTENER") else { return };
    eprintln!("[echoledger] capture: listener {number}: its test asks: {how}");
    match how.as_str() {
        "hangs" => loop {
            std::thread::park();
        },
        "slow" => std::thread::sleep(Duration::from_secs(5)),
        _ => {}
    }
}

impl Listener {
    /// None: another one is there still, or no thread could start.
    fn open(number: u64, output: Option<String>, listens: &'static AtomicBool) -> Option<Self> {
        // A tap that hangs in its opening would only hold up this one.
        if OPENINGS.hangs(true, OPENS_WITHIN) || listens.swap(true, Ordering::SeqCst) {
            return None;
        }
        let only = Listens(listens);
        let (open, closed) = channel::<()>();
        let hears = Arc::new(OnceLock::new());
        let says = hears.clone();
        let listen = move || {
            let (_only, since) = (only, Instant::now());
            pretend_slow(number);
            let say = |line: String| (number <= LISTENERS_SAID).then(|| eprintln!("[echoledger] capture: {line}"));
            // The sender is gone as soon as nobody wants it, and with the recording. Nothing is ever sent.
            let wanted = || closed.try_recv() != Err(TryRecvError::Disconnected);
            // It takes no side.
            let (route, no_side) = (Route { mic: None, output }, Streams { mic: false, system: false });
            let opened = {
                let _under_way = OPENINGS.begins(true);
                unsafe { open_stream(&route, no_side, true, Arc::default(), None, &wanted) }
            };
            match opened {
                Ok(mut stream) => {
                    stream.records(channel().0);
                    say(format!("listener {number}: a second tap listens beside the recording"));
                    if let Some(counts) = &stream.counts {
                        let _ = says.set(counts.clone());
                    }
                    let _ = closed.recv();
                    let clear_ms = stream.counts.as_ref().map_or(0, |counts| counts.so_far().clear_ms);
                    close_stream(stream);
                    say(format!("listener {number}: closed after {:.1} s, it heard {clear_ms} ms of clear sound", since.elapsed().as_secs_f64()));
                }
                Err(_) if !wanted() => {}
                Err(error) => {
                    say(format!("listener {number}: could not open ({error})"));
                }
            }
        };
        std::thread::Builder::new().name("el-audio-listener".into()).spawn(listen).ok()?;
        Some(Self { number, hears, _open: open })
    }
}

/// The devices a recording of `streams` should be on now.
fn devices_now(streams: Streams) -> Route {
    devices_but(streams, None)
}

fn default_device(selector: AudioObjectPropertySelector) -> Option<String> {
    let system_object = kAudioObjectSystemObject as AudioObjectID;
    // SAFETY: plain property reads.
    unsafe { get_u32(system_object, selector, kAudioObjectPropertyScopeGlobal, None).filter(|&device| device != 0).and_then(|device| device_uid(device)) }
}

/// The chosen microphone while it is connected, else the default input device.
fn wanted_mic() -> Option<String> {
    super::preferred_mic().filter(|chosen| input_devices().iter().any(|d| d.id == *chosen)).or_else(|| default_device(kAudioHardwarePropertyDefaultInputDevice))
}

/// The same, once a combined microphone gave nothing ([`microphone_for`]).
fn devices_but(streams: Streams, gives_nothing: Option<&Combined>) -> Route {
    let mic = streams.mic.then(wanted_mic).flatten().map(|mic| microphone_for(mic, gives_nothing));
    Route { mic, output: default_device(kAudioHardwarePropertyDefaultOutputDevice) }
}

/// How a recording's streams open: each in a thread of its own, waited for only so long.
fn door(tap_empty: Arc<AtomicU64>) -> Door<Stream> {
    let open = move |asked: &Asked, wanted: &dyn Fn() -> bool| {
        // Held until this returns: our own stream runs by then.
        let _warm = before_tap(asked.streams);
        let opened_at = (!asked.quickly).then(Instant::now);
        let open = |route: &Route| unsafe { open_stream(route, asked.streams, asked.with_tap, tap_empty.clone(), opened_at, wanted) };
        opens_without_parts(asked, wanted, Combined::read, open)
    };
    // Some rounds, so that the stream it takes the place of has had the same moment.
    Door::new(open, close_stream, |stream| stream.packets.load(Ordering::Relaxed) >= 3, &OPENINGS, OPENS_WITHIN)
}

impl MacHost {
    /// Opens a stream on `route`: with its tap, else for a call without it, so the microphone still records. A voice
    /// note of the microphone never has the tap, and nor does a call once its tap held a stream back.
    /// `quickly`: after a stop of the system's sound (`sound_stops`).
    fn open_on(&mut self, route: &Route, quickly: bool) -> Result<Stream, CaptureError> {
        let stop = self.stop.clone();
        let opened = self.door.open(route, self.wanted(), quickly, &|| !stop.load(Ordering::SeqCst))?;
        Ok(self.takes(opened, quickly))
    }

    fn wanted(&self) -> Streams {
        if self.tap_held_back { Streams { mic: true, system: false } } else { self.streams }
    }

    /// The stream that opened records from here on. Why it has no tap is told, if it has none.
    fn takes(&mut self, (mut stream, failure): (Stream, Option<String>), quickly: bool) -> Stream {
        // One that came late has its time for the first sound from now on.
        stream.opened_at = stream.opened_at.map(|at| if at.elapsed() >= OPENS_WITHIN { Instant::now() } else { at });
        stream.records(self.tx.clone());
        let failure = if self.tap_held_back { Some(super::TAP_GAVE_NOTHING.to_owned()) } else { failure };
        match failure {
            // Told only when it stays ([`Self::tell_of_the_tap`]).
            Some(failure) if quickly && failure != NOT_YET => {
                self.tap_failed.get_or_insert_with(|| (failure, Instant::now()));
            }
            failure => {
                self.tap_failed = None;
                *self.system_failure.lock().unwrap_or_else(|p| p.into_inner()) = failure;
            }
        }
        stream
    }

    fn tell_of_the_tap(&mut self, now: Instant) {
        if let Some((failure, _)) = self.tap_failed.take_if(|(_, since)| now.saturating_duration_since(*since) >= TAP_MAY_FAIL_FOR) {
            *self.system_failure.lock().unwrap_or_else(|p| p.into_inner()) = Some(failure);
        }
    }
}

impl CaptureHost for MacHost {
    type Stream = Stream;

    fn want(&self) -> Route {
        devices_but(self.streams, self.gives_nothing.as_ref())
    }

    fn look_at_mic(&mut self, stream: &Stream) {
        let Some(taken_apart) = &stream.taken_apart else { return };
        if self.gives_nothing.as_ref() != Some(&taken_apart.mic) && taken_apart.gives_nothing(self.packets(stream), Instant::now()) {
            eprintln!("[echoledger] capture: the combined microphone gives no sound in {} parts (a place for it: {}); another microphone is looked for", taken_apart.mic.parts.len(), taken_apart.has_place);
            self.gives_nothing = Some(taken_apart.mic.clone());
        }
    }

    fn parts_moved(&self, stream: &Stream) -> bool {
        // One that is gone altogether is a change of the microphone.
        stream.taken_apart.as_ref().is_some_and(|taken_apart| Combined::read(&taken_apart.mic.id).is_some_and(|now| now != taken_apart.mic))
    }

    fn tries_again(&mut self) -> bool {
        self.tap_held_back = false;
        // On its way already: the microphone is not interrupted for that.
        !self.door.owes_the_other_side()
    }

    fn has_come(&mut self) -> bool {
        let (streams, gives_nothing) = (self.streams, self.gives_nothing.as_ref());
        match self.door.came(|| devices_but(streams, gives_nothing)) {
            Came::Nothing => false,
            Came::Stream => {
                eprintln!("[echoledger] capture: the computer has opened its sound");
                true
            }
            Came::Failed(why) => {
                // It opened and gave nothing: the next streams open without it, until the person tries again.
                self.tap_held_back |= why == super::TAP_GAVE_NOTHING;
                *self.system_failure.lock().unwrap_or_else(|p| p.into_inner()) = Some(why);
                false
            }
        }
    }

    fn open(&mut self, route: &Route) -> Result<Stream, String> {
        self.open_on(route, false).map_err(|e| e.to_string())
    }

    fn open_quickly(&mut self, route: &Route) -> Result<Stream, String> {
        self.open_on(route, true).map_err(|e| e.to_string())
    }

    fn close(&mut self, stream: Stream) {
        let (packets, open_for) = (stream.packets.load(Ordering::Relaxed), stream.opened_at.map_or(Duration::ZERO, |at| at.elapsed()));
        if packets == 0 {
            eprintln!("[echoledger] capture: the stream gave no audio in {} ms (system tap: {})", open_for.as_millis(), stream.tap != 0);
        }
        if !self.tap_held_back && super::tap_held_back(stream.tap != 0, self.streams, packets, open_for) {
            eprintln!("[echoledger] capture: opening it again without the system tap; the microphone records alone");
            self.tap_held_back = true;
        }
        close_stream(stream);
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

    fn counted(&self, stream: &Stream) -> Option<Counted> {
        // A stream whose tap could not open is counted too: it brings nothing of the other side. But a tap that is held back stays
        // away whatever a listener hears, and one that has not come yet joins by itself.
        stream.counts.as_ref().filter(|_| !self.tap_held_back && !self.door.owes_the_other_side()).map(|counts| counts.so_far())
    }

    fn opened_at(&self, _looked: Instant) -> Instant {
        Instant::now()
    }

    fn beside(&mut self, route: &Route, number: Option<u64>) -> Option<Counted> {
        self.tell_of_the_tap(Instant::now());
        if self.listener.as_ref().map(|listener| listener.number) != number {
            // Its sender goes with it, and it closes. Nobody waits for that.
            self.listener = None;
        }
        if self.listener.is_none() && let Some(number) = number {
            self.listener = Listener::open(number, route.output.clone(), self.listens);
        }
        let is_kept_away = number.is_some() && self.listener.is_none() && self.listens.load(Ordering::SeqCst);
        if self.kept_away.look(is_kept_away, Instant::now()) {
            eprintln!("[echoledger] capture: a second tap hangs for {} s: no other one can listen until it comes back or the app starts again", KEPT_AWAY_FOR.as_secs());
        }
        self.listener.as_ref()?.hears.get().map(|counts| counts.so_far())
    }
}

impl MacBackend {
    /// Opens the first stream (its error is the recording's) and watches the devices from then on. Given up when `goes_on` says so.
    pub fn start(streams: Streams, tx: Sender<AudioChunk>, goes_on: &dyn Fn() -> bool) -> Result<Self, CaptureError> {
        let system_failure = Arc::new(std::sync::Mutex::new(None));
        let tap_empty = Arc::new(AtomicU64::new(0));
        let stop = Arc::new(AtomicBool::new(false));
        let mut host = MacHost { streams, tx, door: door(tap_empty.clone()), stop: stop.clone(), system_failure: system_failure.clone(), tap_held_back: false, tap_failed: None, listener: None, listens: &LISTENS, kept_away: KeptAway::default(), gives_nothing: None };
        let (route, opened) = host.door.open_first(move || devices_now(streams), streams, move || super::asks_for(streams), goes_on)?;
        let first = host.takes(opened, false);
        let log = DeviceLog::default();
        let begins_on = route.clone();
        let supervisor = Supervisor::new(first, route, streams.mic, streams.system, Instant::now());
        let retry = Arc::new(AtomicBool::new(false));
        let (watching, notices, retrying) = (stop.clone(), log.clone(), retry.clone());
        let missing = Arc::new(std::sync::Mutex::new(Vec::new()));
        let missed = missing.clone();
        let watcher = std::thread::Builder::new()
            .name("el-audio-devices".into())
            .spawn(move || {
                // Here and not before: macOS may take long to answer, and the start of a recording waits for nothing without a limit.
                if streams.mic && let Some(news) = begins_with_another(&begins_on) {
                    notices.push(news);
                }
                let mut told = 0;
                let tells = |holes: Vec<Hole>| {
                    for hole in holes {
                        told += 1;
                        if told <= missing_sound::MOST {
                            let was = if hole.maybe { "may have been" } else { "was" };
                            eprintln!("[echoledger] capture: the other side {was} missing for {} ms, {}", hole.ms(), if hole.in_pieces { "it came in pieces" } else { "nothing of it came" });
                        }
                        missed.lock().unwrap_or_else(|p| p.into_inner()).push(hole);
                    }
                };
                watch(host, supervisor, &watching, &retrying, &notices, tells, close_stream)
            })
            .map_err(|e| CaptureError::Device(e.to_string()))?;
        Ok(Self { stop, log, missing, watcher: Some(watcher), system_failure, retry, tap_empty })
    }
}

/// What stands where among the aggregate's input buffers ([`mic_buffer`]).
#[derive(Clone, Copy)]
struct Layout {
    output_inputs: usize,
    same_device: bool,
    has_mic: bool,
    with_tap: bool,
}

/// One block of the aggregate device: both sides in mono, and its moment. `counts` counts it. `places`: where the microphone stands,
/// when [`mic_buffer`] cannot say it.
///
/// # Safety
/// `list` is followed by as many buffers as it says, each with as much data as it says, as Core Audio hands them over.
unsafe fn read_block(list: &AudioBufferList, time: &AudioTimeStamp, layout: Layout, places: Option<&Places>, counts: Option<&Counts>) -> RawPacket {
    let buffers = unsafe { std::slice::from_raw_parts(list.mBuffers.as_ptr(), list.mNumberBuffers as usize) };
    let read = |i: usize| -> Vec<f32> {
        let b = &buffers[i];
        if b.mData.is_null() || b.mNumberChannels == 0 {
            return Vec::new();
        }
        let samples = unsafe { std::slice::from_raw_parts(b.mData as *const f32, b.mDataByteSize as usize / 4) };
        downmix_to_mono(samples, b.mNumberChannels as usize)
    };
    let Layout { output_inputs, same_device, has_mic, with_tap } = layout;
    let count = buffers.len();
    let mic = match places {
        Some(places) if places.combined => mixed(places.among(count).iter().map(|&at| read(at))),
        _ => {
            let usual = mic_buffer(count, output_inputs, same_device, with_tap).filter(|_| has_mic);
            usual.or_else(|| places?.among(count).first().copied()).map(read).unwrap_or_default()
        }
    };
    let system = buffers.len().checked_sub(1).filter(|_| with_tap).map(read).unwrap_or_default();
    let ts_ns = unsafe { AudioConvertHostTimeToNanos(time.mHostTime) };
    if let Some(counts) = counts {
        counts.block(time.mFlags.contains(AudioTimeStampFlags::SampleTimeValid).then_some(time.mSampleTime), ts_ns, mic.len().max(system.len()), &system);
    }
    RawPacket { mic, system, ts_ns }
}

/// What counts a stream's blocks: only on a macOS where a stop of the system's sound breaks a tap.
fn counts_on(macos: u32, rate: u32) -> Option<Arc<Counts>> {
    breaks_taps(macos).then(|| Arc::new(Counts::new(rate)))
}

/// Opens the stream that is `asked` for, and when that fails with the parts of a combined microphone in it, once more without them: the
/// other side is recorded meanwhile, and the next look takes another microphone ([`MacHost::look_at_mic`]).
fn opens_without_parts(asked: &Asked, wanted: &dyn Fn() -> bool, read: impl Fn(&str) -> Option<Combined>, open: impl Fn(&Route) -> Result<Stream, CaptureError>) -> Result<Stream, CaptureError> {
    let error = match open(&asked.route) {
        Ok(stream) => return Ok(stream),
        Err(error) => error,
    };
    let Some(mic) = asked.route.mic.as_deref().filter(|_| asked.streams.mic && wanted()).and_then(read) else { return Err(error) };
    eprintln!("[echoledger] capture: it could not open with the combined microphone ({error}); once more without it");
    let mut stream = open(&Route { mic: None, output: asked.route.output.clone() })?;
    stream.taken_apart = Some(TakenApart { mic, has_place: false, brought: Arc::default(), blocks_since: OnceLock::new() });
    Ok(stream)
}

/// Builds the tap and the aggregate device on `route` and starts them. Without `with_tap` (a call whose tap could not
/// open) the aggregate has the devices only and records the microphone. `opened_at`: none after a stop of the system's sound.
/// `wanted` is asked before anything opens and before the device starts.
unsafe fn open_stream(route: &Route, streams: Streams, with_tap: bool, tap_empty: Arc<AtomicU64>, opened_at: Option<Instant>, wanted: &dyn Fn() -> bool) -> Result<Stream, CaptureError> {
    let nobody = || CaptureError::Device("nobody wants it any more".into());
    if !wanted() {
        return Err(nobody());
    }
    let output_uid = route.output.clone().ok_or_else(|| CaptureError::Device("no default output device".into()))?;
    let input_uid = route.mic.clone().filter(|_| streams.mic);
    // A combined microphone stands in our device as its parts: macOS leaves it out as a whole, and says nothing.
    let combined = input_uid.as_deref().and_then(Combined::read);
    let mics: Vec<String> = combined.as_ref().map_or_else(|| input_uid.iter().cloned().collect(), |combined| combined.parts.clone());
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
    let uids = subdevice_uids(&output_uid, mics.iter().map(String::as_str));
    for (i, uid) in uids.iter().copied().enumerate() {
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
    // With it the device starts with the first sound of the tap. After a stop nothing waits for that, the microphone least of all.
    let waits_for_sound = with_tap && opened_at.is_some();
    let values: [&CFType; 8] = [&uid_value, &name, &main_value, yes, no, if waits_for_sound { yes } else { no }, sub_array.as_ref(), tap_array.as_ref()];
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
    // A listener takes neither side, and says its own few lines.
    if streams.mic || streams.system {
        eprintln!("[echoledger] macOS aggregate input streams (channels): {stream_channels:?}");
    }
    let has_mic = input_uid.is_some();
    let layout = Layout { output_inputs, same_device, has_mic, with_tap };
    // An ordinary microphone is looked up in what macOS made of our device only where it is missing: a combined output is left out of it
    // too.
    let is_missing = has_mic && mic_buffer(stream_channels.len(), output_inputs, same_device, with_tap).is_none();
    let places = (combined.is_some() || is_missing).then(|| {
        let asked = uids.iter().map(|uid| (uid.to_string(), unsafe { device_with_uid(uid).map_or(0, |device| input_stream_channels(device).len()) })).collect();
        Places::of(&[asked, unsafe { sub_devices(aggregate) }], &mics, with_tap, combined.is_some())
    });
    let brought = Arc::new(AtomicU64::new(0));
    let taken_apart = combined.map(|mic| {
        let now = places.as_ref().map_or(0, |places| places.among(stream_channels.len()).len());
        eprintln!("[echoledger] capture: the microphone is a combined device; {now} of its {} microphones are recorded", mic.parts.len());
        TakenApart { has_place: !mic.parts.is_empty(), mic, brought: brought.clone(), blocks_since: OnceLock::new() }
    });

    // IOProc copies into a channel; a worker thread downmixes + resamples to 16 kHz (no heavy work on the HAL thread).
    let (raw_tx, raw_rx) = channel::<RawPacket>();
    let packets = Arc::new(AtomicU64::new(0));
    let counted = packets.clone();
    let counts = counts_on(crate::mac_check::native::version().0, device_rate);
    let counting = counts.clone();
    let block = RcBlock::new(
        move |_now: NonNull<AudioTimeStamp>, input: NonNull<AudioBufferList>, in_time: NonNull<AudioTimeStamp>, _out: NonNull<AudioBufferList>, _out_time: NonNull<AudioTimeStamp>| {
            counted.fetch_add(1, Ordering::Relaxed);
            let packet = unsafe { read_block(input.as_ref(), in_time.as_ref(), layout, places.as_ref(), counting.as_deref()) };
            if !packet.mic.is_empty() {
                brought.fetch_add(1, Ordering::Relaxed);
            }
            // A tap macOS does not let through gives buffers with no data (mDataByteSize 0), unlike one with nothing to
            // hear, which gives zero-valued frames: only the first is the permission (`audio::health::SystemSide`).
            if with_tap && packet.system.is_empty() {
                tap_empty.fetch_add(1, Ordering::Relaxed);
            }
            let _ = raw_tx.send(packet);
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
    let (recording, waits) = channel::<Sender<AudioChunk>>();
    let worker = std::thread::Builder::new()
        .name("el-audio-mac".into())
        .spawn(move || {
            // Closed before anybody took it: it writes nothing.
            let Ok(tx) = waits.recv() else { return };
            write_packets(&raw_rx, &finishing, device_rate, [want_mic, want_system], &tx);
        })
        .map_err(|e| CaptureError::Device(e.to_string()))?;

    // The first start triggers the one-time "System Audio Recording" prompt (tie to a user action).
    let starts = wanted();
    let status = if starts { unsafe { AudioDeviceStart(aggregate, proc_id) } } else { 0 };
    let stream = Stream { aggregate, tap, proc_id, block: Some(block), _queue: queue, worker: Some(worker), finish, recording: Some(recording), packets, counts, device_rate, opened_at, taken_apart, _hears_us: hears_us };
    if status != 0 || !starts {
        close_stream(stream);
        return Err(if starts { CaptureError::Permission(format!("start capture (OSStatus {status})")) } else { nobody() });
    }
    Ok(stream)
}

/// The worker of a stream: the packets of the sides that are wanted, in the recording's rate, until the stream is closed and every one
/// of them is written, with the last 2 ms that the conversion still holds then (`TimedResampler::end`).
fn write_packets(packets: &Receiver<RawPacket>, finishing: &AtomicBool, device_rate: u32, wanted: [bool; 2], tx: &Sender<AudioChunk>) {
    let mut sides = [Channel::Mic, Channel::System].map(|channel| (channel, TimedResampler::new(device_rate, TARGET_RATE)));
    let send = |channel, pieces: Vec<(u64, Vec<f32>)>| {
        pieces.into_iter().all(|(ts_ns, samples)| tx.send(AudioChunk { channel, samples, ts_ns: Some(ts_ns), discontinuity: false }).is_ok())
    };
    loop {
        // The sender lives in the IOProc's block, which Core Audio may hold on to: the flag ends this.
        let packet = match packets.recv_timeout(Duration::from_millis(100)) {
            Ok(packet) => packet,
            Err(RecvTimeoutError::Timeout) if finishing.load(Ordering::SeqCst) => break,
            Err(RecvTimeoutError::Timeout) => continue,
            Err(RecvTimeoutError::Disconnected) => break,
        };
        for ((channel, side), sound) in sides.iter_mut().zip([&packet.mic, &packet.system]) {
            if wanted[channel.index()] && !sound.is_empty() && !send(*channel, side.packet(sound, packet.ts_ns)) {
                return; // Nobody records any more.
            }
        }
    }
    for (channel, side) in &mut sides {
        send(*channel, side.end().into_iter().collect());
    }
}

/// Teardown order from Apple's sample / AudioCap: stop → destroy IOProc → destroy aggregate → destroy tap. Then the
/// worker writes what is queued and ends (every captured packet is in the recorder's channel when this returns).
fn close_stream(mut stream: Stream) {
    unsafe {
        AudioDeviceStop(stream.aggregate, stream.proc_id);
        AudioDeviceDestroyIOProcID(stream.aggregate, stream.proc_id);
        AudioHardwareDestroyAggregateDevice(stream.aggregate);
        if stream.tap != 0 {
            AudioHardwareDestroyProcessTap(stream.tap);
        }
    }
    drop(stream.block.take());
    stream.finish.store(true, Ordering::SeqCst);
    drop(stream.recording.take());
    if let Some(worker) = stream.worker.take() {
        let _ = worker.join();
    }
}

impl CaptureBackend for MacBackend {
    fn kind(&self) -> BackendKind {
        BackendKind::CoreAudioTap
    }

    fn stop(&mut self) {
        self.stop.store(true, Ordering::SeqCst);
        ends_within(self.watcher.take(), CLOSES_WITHIN);
    }

    fn take_notices(&mut self) -> Vec<DeviceNotice> {
        self.log.take()
    }

    fn take_missing(&mut self) -> Vec<Hole> {
        std::mem::take(&mut *self.missing.lock().unwrap_or_else(|p| p.into_inner()))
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
    use objc2_core_audio_types::AudioBuffer;
    use std::cell::Cell;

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

    /// The buffers as Core Audio hands them over: the count, and one after the other.
    #[repr(C)]
    struct Buffers<const N: usize> {
        count: u32,
        buffers: [AudioBuffer; N],
    }

    /// Reads one block with these buffers (channels, samples) and this first frame, valid or not.
    fn one_block<const N: usize>(sounds: [(u32, &[f32]); N], frame: f64, valid: bool, layout: Layout, counts: &Counts) -> RawPacket {
        block_of(sounds, frame, valid, layout, None, counts)
    }

    /// The same with the places of a combined microphone.
    fn block_of<const N: usize>(sounds: [(u32, &[f32]); N], frame: f64, valid: bool, layout: Layout, places: Option<&Places>, counts: &Counts) -> RawPacket {
        let buffers = sounds.map(|(channels, samples)| AudioBuffer { mNumberChannels: channels, mDataByteSize: size_of_val(samples) as u32, mData: samples.as_ptr() as *mut c_void });
        let all = Buffers { count: N as u32, buffers };
        let mut time: AudioTimeStamp = unsafe { std::mem::zeroed() };
        (time.mSampleTime, time.mHostTime) = (frame, 24_000_000);
        time.mFlags = if valid { AudioTimeStampFlags::SampleTimeValid | AudioTimeStampFlags::HostTimeValid } else { AudioTimeStampFlags::HostTimeValid };
        // SAFETY: laid out like an `AudioBufferList` with N buffers, whose sound outlives the call.
        unsafe { read_block(&*(&raw const all).cast::<AudioBufferList>(), &time, layout, places, Some(counts)) }
    }

    #[test]
    fn a_block_s_sides_are_read_and_counted_each_from_its_own_buffer() {
        let speakers = Layout { output_inputs: 0, same_device: false, has_mic: true, with_tap: true };
        let (ours, theirs) = ([0.0_f32; 480], [0.25_f32; 960]);
        let counts = Counts::new(48_000);
        let packet = one_block([(1, &ours), (2, &theirs)], 0.0, true, speakers, &counts);
        assert_eq!((packet.mic, packet.system.len(), packet.system[0]), (ours.to_vec(), 480, 0.25), "two channels are one");
        assert!(packet.ts_ns > 0);
        let counted = counts.so_far();
        assert_eq!((counted.clear_ms, counted.brought_ms), (10, 10), "they speak, our user does not");
        let counts = Counts::new(48_000);
        one_block([(1, &[0.25; 480]), (2, &[0.0; 960])], 0.0, true, speakers, &counts);
        assert_eq!(counts.so_far().clear_ms, 0, "the other way round");
        // A stream whose tap could not open: its microphone's blocks count, and nobody speaks in them.
        let counts = Counts::new(48_000);
        one_block([(1, &[0.25; 480])], 0.0, true, Layout { with_tap: false, ..speakers }, &counts);
        assert_eq!((counts.so_far().clear_ms, counts.so_far().brought_ms), (0, 10));
        // A listener has the tap alone, or after the inputs of a headset, and never reads a microphone.
        for (output_inputs, same_device) in [(0, false), (1, false), (1, true)] {
            let (listener, counts) = (Layout { output_inputs, same_device, has_mic: false, with_tap: true }, Counts::new(48_000));
            let packet = if output_inputs == 0 { one_block([(2, &theirs)], 0.0, true, listener, &counts) } else { one_block([(1, &ours), (2, &theirs)], 0.0, true, listener, &counts) };
            assert_eq!((packet.mic.len(), counts.so_far().clear_ms), (0, 10));
        }
    }

    /// A recording with its own word for "a listener is there": tests run side by side.
    fn a_host() -> MacHost {
        MacHost { streams: Streams { mic: true, system: true }, tx: channel().0, door: door(Arc::default()), stop: Arc::default(), system_failure: Arc::default(), tap_held_back: false, tap_failed: None, listener: None, listens: Box::leak(Box::default()), kept_away: KeptAway::default(), gives_nothing: None }
    }

    fn a_stream(counts: Option<Arc<Counts>>) -> Stream {
        Stream {
            aggregate: 0,
            tap: 0,
            proc_id: None,
            block: None,
            _queue: DispatchQueue::new("com.echoledger.test", None),
            worker: None,
            finish: Arc::default(),
            recording: None,
            packets: Arc::default(),
            counts,
            opened_at: None,
            device_rate: 48_000,
            _hears_us: None,
            taken_apart: None,
        }
    }

    /// Until this is so, for five seconds at most.
    fn soon(mut is: impl FnMut() -> bool) -> bool {
        let since = Instant::now();
        while since.elapsed() < Duration::from_secs(5) {
            if is() {
                return true;
            }
            std::thread::sleep(Duration::from_millis(5));
        }
        false
    }

    #[test]
    fn a_stream_is_watched_where_a_stop_breaks_taps_and_not_when_its_tap_stays_away_on_purpose() {
        let mut host = a_host();
        let watched = a_stream(Some(Arc::new(Counts::new(48_000))));
        assert_eq!(host.counted(&watched), Some(Counted::default()), "with a tap or without one");
        host.tap_held_back = true;
        assert_eq!(host.counted(&watched), None);
        host.tap_held_back = false;
        assert_eq!(host.counted(&a_stream(None)), None, "any other macOS");
        assert_eq!([14, 15, 16, 26, 27].map(|macos| counts_on(macos, 48_000).is_some()), [false, false, true, true, false]);
        // At the device's own rate: a headset in a call has 16,000.
        let counts = counts_on(26, 16_000).unwrap();
        counts.block(None, 1, 1_600, &[]);
        assert_eq!(counts.so_far().brought_ms, 100);
    }

    #[test]
    fn a_listener_that_cannot_open_says_nothing_and_makes_room_for_the_next_one() {
        // Without an output none can open.
        let mut host = a_host();
        assert_eq!(host.beside(&Route::default(), None), None);
        assert!(host.listener.is_none() && !host.listens.load(Ordering::SeqCst), "none is wanted");
        for number in 1..4 {
            assert!(soon(|| {
                assert_eq!(host.beside(&Route::default(), Some(number)), None);
                host.listener.as_ref().is_some_and(|listener| listener.number == number)
            }));
            assert!(soon(|| !host.listens.load(Ordering::SeqCst)), "its thread is gone");
        }
        host.beside(&Route::default(), Some(3));
        assert!(!host.listens.load(Ordering::SeqCst), "the same number is asked once");
        host.beside(&Route::default(), None);
        assert!(host.listener.is_none());
    }

    #[test]
    fn a_device_that_nobody_wants_any_more_is_never_started() {
        // Asked before anything is opened: no tap, no device.
        let asked = Cell::new(0);
        let nobody = || {
            asked.set(asked.get() + 1);
            false
        };
        let route = Route { mic: None, output: Some("there is no such device".into()) };
        let error = unsafe { open_stream(&route, Streams { mic: false, system: false }, true, Arc::default(), None, &nobody) }.err();
        assert_eq!((error.map(|error| error.to_string()), asked.get()), (Some(CaptureError::Device("nobody wants it any more".into()).to_string()), 1));
        // And what no test can do without a real sound card stands where it belongs.
        let code = include_str!("macos.rs");
        let part = |from: &str| {
            let part = &code[code.find(from).unwrap()..];
            &part[..part.find("\n}\n").unwrap()]
        };
        let in_order = |part: &str, steps: &[&str]| {
            let mut from = 0;
            for step in steps {
                from += part[from..].find(step).unwrap_or_else(|| panic!("{step}, in its place")) + step.len();
            }
        };
        in_order(part("unsafe fn open_stream("), &["if !wanted() {", "AudioHardwareCreateProcessTap(", "let counts = counts_on(crate::mac_check::native::version().0, device_rate);", "let starts = wanted();", "if starts { unsafe { AudioDeviceStart(", "if status != 0 || !starts {", "close_stream(stream);"]);
        in_order(part("impl Listener {"), &["Route { mic: None, output }, Streams { mic: false, system: false }", "no_side, true, Arc::default(), None, &wanted)", "stream.records(channel().0);", "says.set(counts.clone())", "closed.recv()", "close_stream(stream);", "Err(_) if !wanted() => {}"]);
        in_order(part("impl CaptureHost for MacHost {"), &["fn open(", "self.open_on(route, false)", "fn open_quickly(", "self.open_on(route, true)"]);
        // What is asked without a limit is asked beside the start, which waits for nothing of it.
        in_order(part("impl MacBackend {"), &["Supervisor::new(first, route, ", ".spawn(move || {", "begins_with_another(&begins_on)", "watch(host, supervisor, "]);
        in_order(part("impl MacBackend {"), &["let (route, opened) = host.door.open_first(move || devices_now(streams), streams, move || super::asks_for(streams), goes_on)", "host.takes(opened, false)", "Supervisor::new(first, route, ", "missed.lock()", "watch(host, supervisor, &watching, &retrying, &notices, tells, close_stream)"]);
    }

    #[test]
    fn while_one_listener_hangs_there_is_no_other_one_in_any_recording() {
        let (mut first, mut second) = (a_host(), a_host());
        second.listens = first.listens;
        // It hangs in its opening: its thread keeps the word.
        let hangs = Listens(first.listens);
        first.listens.store(true, Ordering::SeqCst);
        for number in 1..20 {
            for host in [&mut first, &mut second] {
                assert_eq!(host.beside(&Route::default(), Some(number)), None);
                assert!(host.listener.is_none());
            }
        }
        drop(hangs);
        assert!(soon(|| {
            second.beside(&Route::default(), Some(20));
            second.listener.is_some()
        }));
    }

    #[test]
    fn a_listener_that_hangs_for_half_a_minute_is_said_once_in_a_recording() {
        let (mut kept, t0) = (KeptAway::default(), Instant::now());
        let at = |seconds: u64| t0 + Duration::from_secs(seconds);
        // One that closes late, again and again, is nothing.
        for second in 0..=200 {
            assert!(!kept.look(second % 25 != 0, at(second)));
        }
        let said: Vec<u64> = (201..500).filter(|&second| kept.look(true, at(second))).collect();
        assert_eq!(said, [231]);
        assert!(!kept.look(false, at(500)) && !kept.look(true, at(501)) && !kept.look(true, at(600)), "once");
        // In the recording: its time runs only while another one is in the way.
        let mut host = a_host();
        host.listens.store(true, Ordering::SeqCst);
        host.beside(&Route::default(), None);
        assert!(host.kept_away.since.is_none(), "none is wanted");
        host.beside(&Route::default(), Some(1));
        let since = host.kept_away.since;
        host.beside(&Route::default(), Some(2));
        assert!(since.is_some() && host.kept_away.since == since, "the next number has the same trouble");
        host.listens.store(false, Ordering::SeqCst);
        host.beside(&Route::default(), Some(2));
        assert!(host.listener.is_some() && host.kept_away.since.is_none());
    }

    #[test]
    fn what_a_listener_counts_is_heard_and_it_closes_when_it_is_not_wanted() {
        let mut host = a_host();
        let ((open, closed), counts) = (channel::<()>(), Arc::new(Counts::new(48_000)));
        counts.block(None, 7, 480, &[0.1; 480]);
        host.listener = Some(Listener { number: 4, hears: Arc::new(OnceLock::from(counts.clone())), _open: open });
        assert_eq!(host.beside(&Route::default(), Some(4)), Some(counts.so_far()));
        assert_eq!(closed.try_recv(), Err(TryRecvError::Empty));
        assert_eq!(host.beside(&Route::default(), None), None);
        assert_eq!(closed.try_recv(), Err(TryRecvError::Disconnected), "that ends its thread");
    }

    #[test]
    fn a_tap_that_could_not_open_after_a_stop_is_told_only_when_it_stays_away() {
        let (mut host, now) = (a_host(), Instant::now());
        host.tap_failed = Some(("why".into(), now));
        host.tell_of_the_tap(now + Duration::from_millis(4_900));
        assert_eq!(*host.system_failure.lock().unwrap(), None);
        host.tell_of_the_tap(now + Duration::from_secs(5));
        assert_eq!((host.system_failure.lock().unwrap().as_deref(), &host.tap_failed), (Some("why"), &None));
    }

    #[test]
    fn a_stop_is_read_from_the_frame_s_number_only_where_the_system_says_that_it_is_one() {
        let layout = Layout { output_inputs: 0, same_device: false, has_mic: true, with_tap: true };
        for (valid, stops) in [(true, 1), (false, 0)] {
            let counts = Counts::new(48_000);
            for frame in [0.0, 480.0, 20_000.0, 20_480.0] {
                one_block([(1, &[0.0; 480]), (2, &[0.0; 960])], frame, valid, layout, &counts);
            }
            assert_eq!(counts.so_far().stops, stops);
        }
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

    fn uids(all: &[&str]) -> Vec<String> {
        all.iter().map(|uid| uid.to_string()).collect()
    }

    fn subs(all: &[(&str, usize)]) -> Vec<(String, usize)> {
        all.iter().map(|(uid, streams)| (uid.to_string(), *streams)).collect()
    }

    /// A combined device of these, in which every "cable" is a program's.
    fn combined_of(id: &str, all: &[(&str, usize)]) -> Combined {
        combined_without(id, all, &[])
    }

    /// The same, while `gone` were pulled out.
    fn combined_without(id: &str, connected: &[(&str, usize)], gone: &[&str]) -> Combined {
        let all: Vec<&str> = connected.iter().map(|(uid, _)| *uid).chain(gone.iter().copied()).collect();
        Combined::of(id, &subs(connected), Some(&uids(&all)), |uid| uid.starts_with("cable"))
    }

    #[test]
    fn a_cable_beside_a_real_microphone_never_brings_the_other_person_s_voice_to_our_user_s_side() {
        assert_eq!(combined_of("all", &[("cable", 1), ("usb", 1), ("speakers", 0), ("built-in", 1)]).parts, ["usb", "built-in"]);
        // In our device the cable has its place when it is the output, and is not read as the microphone.
        let parts = combined_of("all", &[("cable", 1), ("usb", 1)]).parts;
        assert_eq!(subdevice_uids("cable", parts.iter().map(String::as_str)), ["cable", "usb"]);
        assert_eq!(Places::of(&[subs(&[("cable", 1), ("usb", 1)])], &parts, true, true).among(3), [1]);
        // Nothing but cables: that is what the person chose.
        assert_eq!(combined_of("all", &[("cable", 1), ("cable 16", 1)]).parts, ["cable", "cable 16"]);
        assert_eq!(combined_of("all", &[("cable", 1)]).parts, ["cable"]);
    }

    #[test]
    fn a_cable_never_becomes_our_user_s_voice_when_the_real_microphone_beside_it_is_pulled_out() {
        let whole = combined_of("all", &[("cable", 1), ("usb", 1)]);
        // Pulled out in the call, or not there at its start: the parts are others, the stream opens anew, and the cable is none of them.
        for alone in [
            combined_without("all", &[("cable", 1)], &["usb"]),
            combined_without("all", &[("cable", 1), ("cable 16", 1)], &["usb"]),
            // Only a loudspeaker beside it: the cable carries what the loudspeaker plays.
            combined_of("all", &[("speakers", 0), ("cable", 1)]),
            // Nobody knows what else is in it.
            Combined::of("all", &subs(&[("cable", 1)]), None, |_| true),
        ] {
            assert_eq!(alone.parts, uids(&[]));
            assert_ne!(alone, whole);
            // Whatever stands in our device, no buffer of it is read as our user's.
            let places = Places::of(&[subs(&[("cable", 1)]), subs(&[("cable", 1), ("cable 16", 1)])], &alone.parts, true, true);
            assert!((1..5).all(|buffers| places.among(buffers).is_empty()));
            let (cable, theirs, counts) = ([0.25_f32; 480], [0.5_f32; 960], Counts::new(48_000));
            let layout = Layout { output_inputs: 1, same_device: false, has_mic: true, with_tap: true };
            let packet = block_of([(1, &cable), (2, &theirs)], 0.0, true, layout, Some(&places), &counts);
            assert_eq!((packet.mic, packet.system), (Vec::new(), vec![0.5; 480]));
            // Another real microphone is taken, and never the cable by itself. Without one the person reads the line.
            let input = |id: &str, transport: u32| Input { id: id.into(), transport: Some(transport), is_default: false };
            let cable = || input("cable", kAudioDeviceTransportTypeVirtual);
            assert_eq!(another_microphone(&[cable(), input("built-in", kAudioDeviceTransportTypeBuiltIn)], &alone.parts).as_deref(), Some("built-in"));
            assert_eq!(another_microphone(&[cable()], &alone.parts), None);
        }
        // It is there again: as before.
        assert_eq!(combined_of("all", &[("cable", 1), ("usb", 1)]), whole);
        // Two cables, and the second one does not run in it yet: the first one goes on. Taken from the computer altogether, nobody
        // knows any more that it was one.
        let two = uids(&["cable", "cable 16"]);
        let first_of = |connected: &[&str]| Combined::of("all", &subs(&[("cable", 1)]), Some(&two), |uid| connected.contains(&uid)).parts;
        assert_eq!((first_of(&["cable", "cable 16"]), first_of(&["cable"])), (uids(&["cable"]), uids(&[])));
        // Of two real ones the other one stays.
        assert_eq!(combined_without("all", &[("cable", 1), ("built-in", 1)], &["usb"]).parts, ["built-in"]);
    }

    #[test]
    fn a_combined_microphone_stands_in_our_device_as_its_parts_and_each_is_found() {
        // Two microphones and one device without any.
        let all = combined_of("all", &[("usb", 1), ("speakers", 0), ("built-in", 1)]);
        assert_eq!(all.parts, ["usb", "built-in"]);
        assert_eq!(subdevice_uids("headset", all.parts.iter().map(String::as_str)), ["headset", "usb", "built-in"]);
        assert_eq!(subdevice_uids("built-in", ["usb", "built-in", "usb"]), ["built-in", "usb"], "each one once, the output first");
        // With a headset as the output, whose own microphone nobody chose, and the tap.
        let places = |lists: &[&[(&str, usize)]], tap: bool| Places::of(&lists.iter().map(|list| subs(list)).collect::<Vec<_>>(), &all.parts, tap, true);
        let whole: &[(&str, usize)] = &[("headset", 1), ("usb", 2), ("built-in", 1)];
        assert_eq!(places(&[whole], true).among(5), [1, 3], "the first buffer of each");
        assert_eq!(places(&[whole], false).among(4), [1, 3], "a call without the tap");
        // The output is one of the parts: seen on macOS 15 with BlackHole, two streams, and nothing of the microphone.
        let one = combined_of("a headset", &[("cable", 1)]);
        assert_eq!(Places::of(&[subs(&[("cable", 1)])], &one.parts, true, true).among(2), [0]);
        // One of them did not get in: what was asked for does not make up the buffers, what macOS took does. Should it still come, the
        // blocks are read as they were asked for.
        let late = places(&[&[("speakers", 0), ("usb", 1), ("built-in", 1)], &[("speakers", 0), ("built-in", 1)]], true);
        assert_eq!((late.among(2), late.among(3)), (&[0][..], &[0, 1][..]));
        assert!(late.among(1).is_empty() && late.among(4).is_empty(), "the tap alone, or somebody unknown");
        // No microphone in it.
        assert_eq!(combined_of("two speakers", &[("speakers", 0), ("tv", 0)]).parts, uids(&[]));
    }

    #[test]
    fn an_ordinary_microphone_is_found_in_each_block_as_ever_whatever_macos_said_at_the_opening() {
        let speakers = Layout { output_inputs: 0, same_device: false, has_mic: true, with_tap: true };
        let (ours, theirs, counts) = ([0.25_f32; 480], [0.5_f32; 960], Counts::new(48_000));
        // The list of our device was not all there yet: nothing, or the tap alone.
        for taken in [vec![], subs(&[("speakers", 0)])] {
            let places = Places::of(&[subs(&[("speakers", 0), ("usb", 1)]), taken], &uids(&["usb"]), true, false);
            for places in [None, Some(&places)] {
                let packet = block_of([(1, &ours), (2, &theirs)], 0.0, true, speakers, places, &counts);
                assert_eq!((packet.mic, packet.system), (vec![0.25; 480], vec![0.5; 480]));
            }
        }
        let nobody = Places::of(&[], &uids(&["usb"]), true, false);
        assert_eq!(block_of([(1, &ours), (2, &theirs)], 0.0, true, speakers, Some(&nobody), &counts).mic, vec![0.25; 480]);
        // A combined output is left out of our device with its streams: there the microphone was missing.
        let beside_combined = Layout { output_inputs: 1, ..speakers };
        let places = Places::of(&[subs(&[("combined output", 1), ("usb", 1)]), subs(&[("usb", 1)])], &uids(&["usb"]), true, false);
        assert_eq!(block_of([(1, &ours), (2, &theirs)], 0.0, true, beside_combined, None, &counts).mic, Vec::<f32>::new());
        let packet = block_of([(1, &ours), (2, &theirs)], 0.0, true, beside_combined, Some(&places), &counts);
        assert_eq!((packet.mic, packet.system), (vec![0.25; 480], vec![0.5; 480]));
        // Without any microphone the tap is never one.
        assert_eq!(block_of([(2, &theirs)], 0.0, true, beside_combined, Some(&places), &counts).mic, Vec::<f32>::new());
    }

    #[test]
    fn a_loud_voice_in_two_microphones_is_not_cut_off_and_any_other_stays_as_it_is() {
        let two = |one: f32, other: f32| mixed([vec![one], vec![other]].into_iter())[0];
        assert_eq!((two(0.25, 0.25), two(-0.3, -0.3), two(0.4, -0.4)), (0.5, -0.6, 0.0));
        let steps: Vec<f32> = (0..=20).map(|step| two(step as f32 * 0.05, step as f32 * 0.05)).collect();
        assert!(steps.windows(2).all(|pair| pair[0] < pair[1]) && steps.iter().all(|step| *step <= 1.0), "louder is always louder, and never too much: {steps:?}");
        assert_eq!(two(-0.7, -0.7), -two(0.7, 0.7));
        assert_eq!(mixed([vec![1.0, -0.95]].into_iter()), [1.0, -0.95], "one alone is left as it came");
    }

    #[test]
    fn the_parts_of_a_combined_microphone_are_one_voice_and_the_computer_s_sound_is_never_in_it() {
        let layout = Layout { output_inputs: 0, same_device: false, has_mic: true, with_tap: true };
        let places = Places::of(&[subs(&[("speakers", 0), ("usb", 1), ("built-in", 1)])], &uids(&["usb", "built-in"]), true, true);
        let counts = Counts::new(48_000);
        let (usb, built_in, theirs) = ([0.25_f32; 480], [0.125_f32; 960], [0.5_f32; 960]);
        let packet = block_of([(1, &usb), (2, &built_in), (2, &theirs)], 0.0, true, layout, Some(&places), &counts);
        assert_eq!((packet.mic, packet.system), (vec![0.375; 480], vec![0.5; 480]));
        // Pulled out in the call: the buffers move up, and until the stream opens anew nobody knows whose they are.
        let packet = block_of([(2, &built_in), (2, &theirs)], 480.0, true, layout, Some(&places), &counts);
        assert_eq!((packet.mic, packet.system), (vec![], vec![0.5; 480]), "nothing, and the other side goes on");
        let packet = block_of([(2, &theirs)], 960.0, true, layout, Some(&places), &counts);
        assert_eq!((packet.mic.len(), packet.system.len()), (0, 480));
        // Nobody speaks: silence is sound that comes, not a microphone that gives nothing.
        let packet = block_of([(1, &[0.0; 480]), (2, &[0.0; 960]), (2, &theirs)], 1_440.0, true, layout, Some(&places), &counts);
        assert_eq!(packet.mic, vec![0.0; 480]);
    }

    #[test]
    fn two_rates_in_one_combined_microphone_leave_the_length_as_it_is() {
        assert_eq!(mixed([vec![0.5; 480], vec![0.125; 441]].into_iter()), [vec![0.625; 441], vec![0.5; 39]].concat(), "as long as the longest, never one behind the other");
        assert_eq!(mixed([vec![0.25; 441], vec![0.5; 480]].into_iter()).len(), 480);
        assert_eq!(mixed([vec![], vec![0.5; 480]].into_iter()), vec![0.5; 480], "a part without data takes nothing from the other");
        assert_eq!(mixed(std::iter::empty()), Vec::<f32>::new());
        // Three hours in blocks of ten milliseconds: every block is as long as the tap's.
        let layout = Layout { output_inputs: 0, same_device: false, has_mic: true, with_tap: true };
        let (places, counts, mut lengths) = (Places { combined: true, at: vec![(3, vec![0, 1])] }, Counts::new(48_000), (0, 0));
        let (one, two, tap) = ([0.1_f32; 480], [0.1_f32; 7_680], [0.1_f32; 960]);
        for block in 0..3 * 60 * 60 * 100_u32 / 100 {
            let packet = block_of([(1, &one), (16, &two), (2, &tap)], f64::from(block) * 480.0, true, layout, Some(&places), &counts);
            lengths = (lengths.0 + packet.mic.len(), lengths.1 + packet.system.len());
        }
        assert_eq!(lengths.0, lengths.1);
        assert_eq!(counts.so_far().stops, 0);
    }

    #[test]
    fn a_combined_microphone_that_gives_nothing_is_given_up_once_until_its_parts_change() {
        let now = Instant::now();
        let mic = combined_of("all", &[("usb", 1), ("built-in", 1)]);
        let stream = |has_place: bool, packets: u64, brought: u64| {
            let mut stream = a_stream(None);
            stream.packets.store(packets, Ordering::Relaxed);
            stream.taken_apart = Some(TakenApart { mic: mic.clone(), has_place, brought: Arc::new(AtomicU64::new(brought)), blocks_since: OnceLock::new() });
            stream
        };
        let gives_nothing = |stream: &Stream, after: Duration| stream.taken_apart.as_ref().unwrap().gives_nothing(stream.packets.load(Ordering::Relaxed), now + after);
        assert!(gives_nothing(&stream(false, 0, 0), Duration::ZERO), "none of it was asked for: nothing will ever come");
        assert!(!gives_nothing(&stream(true, 0, 0), Duration::from_secs(60)), "nothing comes at all: macOS may still ask the person");
        // Two seconds of blocks, also when the first of them came late.
        for begins in [0, 60].map(Duration::from_secs) {
            let stream = stream(true, 0, 0);
            assert!(!gives_nothing(&stream, Duration::ZERO) && !gives_nothing(&stream, begins));
            stream.packets.store(3, Ordering::Relaxed);
            assert!(!gives_nothing(&stream, begins), "the first look that sees blocks");
            assert!(!gives_nothing(&stream, begins + Duration::from_millis(1_900)));
            assert!(gives_nothing(&stream, begins + COMBINED_BRINGS_WITHIN), "the other side comes, the microphone does not");
        }
        let quiet = stream(true, 100, 1);
        assert!([0, 3, 3 * 60 * 60].into_iter().all(|after| !gives_nothing(&quiet, Duration::from_secs(after))), "a quiet person");
        // The line of the person begins later than another microphone is there.
        assert!(COMBINED_BRINGS_WITHIN + Duration::from_secs(2) < crate::audio::devices::MIC_SILENT_AFTER);
        // The host keeps it in mind, and only a combined one.
        let mut host = a_host();
        host.look_at_mic(&a_stream(None));
        host.look_at_mic(&stream(true, 100, 100));
        assert_eq!(host.gives_nothing, None);
        host.look_at_mic(&stream(false, 0, 0));
        assert_eq!(host.gives_nothing, Some(mic.clone()));
        assert_ne!(host.gives_nothing, Some(combined_of("all", &[("built-in", 1)])), "with other parts it is tried again");
        assert!(!host.parts_moved(&a_stream(None)), "an ordinary microphone has none");
    }

    #[test]
    fn another_microphone_is_a_real_one_and_first_of_all_one_of_the_combined_device_s_own() {
        let input = |id: &str, transport: u32, is_default: bool| Input { id: id.into(), transport: Some(transport), is_default };
        let (usb, built_in, bluetooth) = (kAudioDeviceTransportTypeUSB, kAudioDeviceTransportTypeBuiltIn, kAudioDeviceTransportTypeBluetooth);
        let combined = || input("all", kAudioDeviceTransportTypeAggregate, true);
        let another = |inputs: &[Input], parts: &[&str]| another_microphone(inputs, &uids(parts));
        assert_eq!(another(&[combined(), input("built-in", built_in, false), input("usb", usb, false)], &["cable", "usb", "built-in"]).as_deref(), Some("usb"), "its own, in its order");
        assert_eq!(another(&[combined(), input("airpods", bluetooth, false), input("built-in", built_in, false)], &["gone"]).as_deref(), Some("built-in"));
        assert_eq!(another(&[input("built-in", built_in, false), input("airpods", bluetooth, true)], &[]).as_deref(), Some("airpods"), "the default one");
        assert_eq!(another(&[combined(), input("usb", usb, false)], &[]).as_deref(), Some("usb"));
        // A program's microphone gives silence, and the person would never be told; a telephone is not woken for this.
        for kind in [kAudioDeviceTransportTypeVirtual, kAudioDeviceTransportTypeContinuityCaptureWireless, kAudioDeviceTransportTypeContinuityCaptureWired, AUTO_AGGREGATE] {
            assert_eq!(another(&[combined(), input("other", kind, false)], &[]), None, "nobody is there: the person is asked for one");
        }
        assert_eq!(another(&[input("cable", kAudioDeviceTransportTypeVirtual, true)], &["cable"]), None);
        assert_eq!(another(&[input("phone", kAudioDeviceTransportTypeContinuityCaptureWireless, false)], &["phone"]).as_deref(), Some("phone"), "chosen by the person as a part");
        assert_eq!(another(&[], &["usb"]), None);
    }

    #[test]
    fn a_combined_microphone_that_cannot_open_never_keeps_the_other_side_from_being_recorded() {
        let asked = |mic: &str, streams: Streams| Asked { route: Route { mic: Some(mic.into()), output: Some("speakers".into()) }, streams, with_tap: true, quickly: false };
        let (both, computer) = (Streams { mic: true, system: true }, Streams { mic: false, system: true });
        let read = |id: &str| (id == "all").then(|| combined_of("all", &[("usb", 1)]));
        // What is tried, and what of it opens: everything without the combined one, or nothing at all.
        let tries = |asked: &Asked, wanted: bool, opens: bool| {
            let tried = std::cell::RefCell::new(Vec::new());
            let opened = opens_without_parts(asked, &|| wanted, read, |route| {
                tried.borrow_mut().push(route.mic.clone());
                if opens && route.mic.as_deref() != Some("all") { Ok(a_stream(None)) } else { Err(CaptureError::Device("busy".into())) }
            });
            (opened, tried.into_inner())
        };
        let (opened, tried) = tries(&asked("all", both), true, true);
        let stream = opened.unwrap_or_else(|error| panic!("the other side is recorded: {error}"));
        assert_eq!(tried, [Some("all".to_string()), None]);
        let mut host = a_host();
        host.look_at_mic(&stream);
        assert_eq!(host.gives_nothing.map(|mic| mic.id).as_deref(), Some("all"), "the next look takes another microphone");
        // Nothing opens: two tries, and the error is told as always.
        let (opened, tried) = tries(&asked("all", both), true, false);
        assert!(opened.is_err() && tried.len() == 2);
        // An ordinary microphone, one that opens, a recording without a microphone, and one that is over: one try, as always.
        assert_eq!(tries(&asked("built-in", both), true, false).1.len(), 1);
        let (opened, tried) = tries(&asked("built-in", both), true, true);
        assert!(opened.is_ok_and(|stream| stream.taken_apart.is_none()) && tried.len() == 1);
        assert_eq!(tries(&asked("all", computer), true, false).1.len(), 1);
        assert_eq!(tries(&asked("all", both), false, false).1.len(), 1);
        // An ordinary device is asked for nothing new: there is none with this id at all.
        assert_eq!(Combined::read("there is no such device"), None);
        assert_eq!(microphone_for("there is no such device".into(), None), "there is no such device");
    }

    #[test]
    fn the_worker_writes_every_side_that_is_wanted_to_its_last_moment_however_the_stream_ends() {
        use crate::audio::dsp::in_rate;
        let tone = |freq: f32| -> Vec<f32> { (0..48_000).map(|n| 0.5 * (std::f32::consts::TAU * freq * n as f32 / 48_000.0).sin()).collect() };
        let given = [tone(440.0), tone(620.0)];
        for (wanted, is_dropped) in [([true, true], false), ([true, true], true), ([true, false], false), ([false, true], true)] {
            let (raw, packets) = channel();
            let (tx, chunks) = channel();
            for (k, (mic, system)) in given[0].chunks(512).zip(given[1].chunks(512)).enumerate() {
                raw.send(RawPacket { mic: mic.to_vec(), system: system.to_vec(), ts_ns: 7_000_000_000 + k as u64 * 512_000_000 / 48 }).unwrap();
            }
            // Core Audio may hold on to the block with the sender: then only the flag says that the stream is closed.
            let held = (!is_dropped).then_some(raw);
            write_packets(&packets, &AtomicBool::new(true), 48_000, wanted, &tx);
            drop((held, tx));
            let chunks: Vec<AudioChunk> = chunks.iter().collect();
            for channel in [Channel::Mic, Channel::System] {
                let side: Vec<&AudioChunk> = chunks.iter().filter(|chunk| chunk.channel == channel).collect();
                if !wanted[channel.index()] {
                    assert!(side.is_empty());
                    continue;
                }
                assert_eq!(side[0].ts_ns, Some(7_000_000_000));
                let sound: Vec<f32> = side.iter().flat_map(|chunk| chunk.samples.iter().copied()).collect();
                assert!(sound == in_rate(&given[channel.index()], 48_000, TARGET_RATE), "{wanted:?}: every sample of the second, and nothing else");
            }
        }
    }
}
