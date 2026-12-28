//! Platform capture backends. Each produces [`AudioChunk`]s (mono f32, 16 kHz, shared clock) for the
//! mic ("Me") and system audio ("Client") on dedicated threads — never on the UI thread.

use std::sync::RwLock;
use std::sync::mpsc::Sender;

use serde::Serialize;

use super::types::{AudioChunk, BackendKind, CaptureError};

/// A microphone the user can pick (B5).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct InputDevice {
    /// Windows endpoint id / macOS device UID (what `inputDevice` stores).
    pub id: String,
    pub name: String,
    /// The system's default microphone for calls.
    pub is_default: bool,
    /// A Bluetooth headset or earbuds (v1.5): in a call their microphone runs in the narrowband hands-free profile, so
    /// the app says "Accuracy is lower with Bluetooth mics".
    pub bluetooth: bool,
}

/// How a microphone is connected, as far as the system says.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum MicBus {
    Bluetooth,
    Other,
    /// The system did not say (the property could not be read).
    Unknown,
}

/// Windows: the bus in an endpoint's device instance id ("{1}.BTHHFENUM\BthHFPAudio\…" for a Bluetooth headset,
/// "{1}.USB\VID_…" or "{1}.HDAUDIO\…" for a wired one); none or empty is unknown.
pub fn bus_of_instance_id(instance_id: Option<&str>) -> MicBus {
    let Some(id) = instance_id.map(str::trim).filter(|i| !i.is_empty()) else { return MicBus::Unknown };
    let id = id.to_ascii_uppercase();
    // BTHLE also covers BTHLEDEVICE (Bluetooth LE Audio).
    if ["BTHENUM", "BTHHFENUM", "BTHLE"].iter().any(|bus| id.contains(bus)) { MicBus::Bluetooth } else { MicBus::Other }
}

/// Names only Bluetooth microphones have ("Headset (WH-1000XM4 Hands-Free AG Audio)", "AirPods Pro", "Galaxy Buds2
/// Pro").
const BLUETOOTH_NAMES: [&str; 5] = ["hands-free", "handsfree", "bluetooth", "airpods", "buds"];

/// Whether a microphone is Bluetooth (pure): the system says so, or its name does. A Bluetooth name counts whatever
/// the bus, because a headset behind the audio chip's Bluetooth offload reports that chip's bus. "Headset" alone
/// counts only when the system says nothing, so a wired "Headset Microphone" on the laptop's audio jack is not one.
pub fn is_bluetooth_mic(bus: MicBus, name: &str) -> bool {
    let name = name.to_lowercase();
    let bluetooth_name = BLUETOOTH_NAMES.iter().any(|word| name.contains(word));
    match bus {
        MicBus::Bluetooth => true,
        MicBus::Other => bluetooth_name,
        MicBus::Unknown => bluetooth_name || name.contains("headset"),
    }
}

/// The microphone a recording opens (pure): the chosen one while it is connected, else the system default.
pub fn mic_in_use<'a>(devices: &'a [InputDevice], preferred: Option<&str>) -> Option<&'a InputDevice> {
    match choose_mic(devices, preferred) {
        Some(id) => devices.iter().find(|d| d.id == id),
        None => devices.iter().find(|d| d.is_default),
    }
}

/// The hands-free profile of Bluetooth sends 8,000 or 16,000 samples a second, squeezed for a telephone call.
const HANDS_FREE_RATE: u32 = 16_000;

/// Whether a microphone sends only telephone sound (pure): a Bluetooth headset in the hands-free profile. Another
/// microphone may take 16,000 a second and take them well, and a rate the system does not say is no answer.
pub fn is_telephone_sound(mic: &InputDevice, rate: Option<u32>) -> bool {
    mic.bluetooth && rate.is_some_and(|rate| (1..=HANDS_FREE_RATE).contains(&rate))
}

/// How many samples a second the microphone sends, read from the system without opening it; none where it can't be read.
pub fn mic_rate(mic: &InputDevice) -> Option<u32> {
    #[cfg(windows)]
    return windows::mic_rate(&mic.id);
    #[cfg(target_os = "macos")]
    return macos::mic_rate(&mic.id);
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = mic;
        None
    }
}

static PREFERRED_MIC: RwLock<Option<String>> = RwLock::new(None);

/// The microphone the next stream opens (`inputDevice`); none follows the system default.
pub fn set_preferred_mic(id: Option<String>) {
    *PREFERRED_MIC.write().unwrap_or_else(|p| p.into_inner()) = id.filter(|i| !i.trim().is_empty());
}

pub fn preferred_mic() -> Option<String> {
    PREFERRED_MIC.read().unwrap_or_else(|p| p.into_inner()).clone()
}

/// The device to open (pure): the preferred one while it is connected, else none (= the system default).
pub fn choose_mic(devices: &[InputDevice], preferred: Option<&str>) -> Option<String> {
    let preferred = preferred?;
    devices.iter().find(|d| d.id == preferred).map(|d| d.id.clone())
}

/// The default microphone first, then by name.
pub fn sort_devices(devices: &mut [InputDevice]) {
    devices.sort_by_key(|d| (!d.is_default, d.name.to_lowercase()));
}

/// The device the sound plays on now (V23-25): its name, whether it is Bluetooth, and what the system says it is.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct OutputDevice {
    pub name: String,
    pub bluetooth: bool,
    pub form: OutputForm,
}

/// What the system says an output device is, before any word of its name.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum OutputForm {
    /// Worn: headphones, a headset, earbuds. The microphone hears only the person.
    Headphones,
    /// Plays to the room: speakers, a line out, a display or TV.
    Speakers,
    /// The system doesn't say (a Bluetooth or USB device on a Mac, an unknown endpoint): its name decides.
    Unknown,
}

/// Windows: an endpoint's form factor (`PKEY_AudioEndpoint_FormFactor`, an `EndpointFormFactor`) (pure). Headphones (3),
/// Headset (5) and Handset (6) are worn; Speakers (1), LineLevel (2), SPDIF (8) and DigitalAudioDisplayDevice (9) play
/// to the room; RemoteNetworkDevice (0), UnknownDigitalPassthrough (7), UnknownFormFactor (10) or none say nothing.
pub fn form_of_endpoint(form_factor: Option<u32>) -> OutputForm {
    match form_factor {
        Some(3 | 5 | 6) => OutputForm::Headphones,
        Some(1 | 2 | 8 | 9) => OutputForm::Speakers,
        _ => OutputForm::Unknown,
    }
}

/// A Mac output's transport type (`kAudioDevicePropertyTransportType`) and, for the built-in output, its data source
/// (`kAudioDevicePropertyDataSource`: 'hdpn' the headphone jack, 'ispk' the speakers) (pure). A display, HDMI or AirPlay
/// plays to the room; Bluetooth, USB and the rest don't say what they are.
pub fn form_of_mac_output(transport: Option<u32>, data_source: Option<u32>) -> OutputForm {
    const BUILT_IN: u32 = u32::from_be_bytes(*b"bltn");
    const HDMI: u32 = u32::from_be_bytes(*b"hdmi");
    const DISPLAY_PORT: u32 = u32::from_be_bytes(*b"dprt");
    const AIRPLAY: u32 = u32::from_be_bytes(*b"airp");
    const HEADPHONE_JACK: u32 = u32::from_be_bytes(*b"hdpn");
    match transport {
        Some(BUILT_IN) => match data_source {
            Some(HEADPHONE_JACK) => OutputForm::Headphones,
            Some(_) => OutputForm::Speakers,
            None => OutputForm::Unknown,
        },
        Some(HDMI | DISPLAY_PORT | AIRPLAY) => OutputForm::Speakers,
        _ => OutputForm::Unknown,
    }
}

/// The system's default output device; none where it can't be read. It is the device the system plays to: a call app
/// set to its own speaker or headset (Zoom's or Teams' own audio settings) can play elsewhere, which this can't see.
pub fn output_device() -> Option<OutputDevice> {
    #[cfg(windows)]
    return windows::output_device();
    #[cfg(target_os = "macos")]
    return macos::output_device();
    #[cfg(not(any(windows, target_os = "macos")))]
    None
}

/// The connected microphones, the default first. Empty where capture is unsupported.
pub fn input_devices() -> Vec<InputDevice> {
    #[cfg(windows)]
    let mut devices = windows::input_devices();
    #[cfg(target_os = "macos")]
    let mut devices = macos::input_devices();
    #[cfg(not(any(windows, target_os = "macos")))]
    let mut devices: Vec<InputDevice> = Vec::new();
    sort_devices(&mut devices);
    devices
}

#[cfg(target_os = "macos")]
pub mod macos;
#[cfg(windows)]
pub mod windows;

/// Which streams to open.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Streams {
    pub mic: bool,
    pub system: bool,
}

pub trait CaptureBackend: Send {
    fn kind(&self) -> BackendKind;
    /// Stops all capture threads and waits for them to exit.
    fn stop(&mut self);
    /// What happened to the devices since this was last asked (Phase 1B).
    fn take_notices(&mut self) -> Vec<crate::audio::devices::DeviceNotice> {
        Vec::new()
    }
    /// Where the other side was missing although it was there, since this was last asked and with [`CaptureBackend::stop`]
    /// (`audio::missing_sound`). Only a Mac whose taps can break knows any.
    fn take_missing(&mut self) -> Vec<crate::audio::missing_sound::Hole> {
        Vec::new()
    }
    /// Why the system side could not open while the microphone records on; none while it is open (or not wanted).
    fn system_failure(&self) -> Option<String> {
        None
    }
    /// Opens the system side again, as soon as it can; false when this backend cannot without a restart.
    fn retry_system(&mut self) -> bool {
        false
    }
    /// IOProc calls so far whose system buffer carried no data at all (a Mac tap macOS does not let through), as
    /// opposed to zero-valued frames (nothing playing): `audio::health::SystemSide`.
    fn system_empty_buffers(&self) -> u64 {
        0
    }
}

/// Whether another app is playing sound now (a Mac: Core Audio's process list, EchoLedger left out). False where it
/// cannot be told.
pub fn others_playing() -> bool {
    #[cfg(target_os = "macos")]
    {
        macos::others_playing()
    }
    #[cfg(not(target_os = "macos"))]
    {
        false
    }
}

pub fn start(streams: Streams, tx: Sender<AudioChunk>) -> Result<Box<dyn CaptureBackend>, CaptureError> {
    start_while(streams, tx, &|| true)
}

/// Whether the computer may be asking the person right now whether EchoLedger may record `streams`: they have not answered yet.
#[cfg(target_os = "macos")]
fn asks_for(streams: Streams) -> bool {
    use crate::permissions::{Access, can_tell_not_asked, read};
    if !can_tell_not_asked() {
        return false;
    }
    let now = read();
    (streams.mic && now.microphone == Access::Unknown) || (streams.system && now.system_audio == Access::Unknown)
}

/// [`start`], given up as soon as nobody wants it any more. A Mac's opening is waited for only so long (`in_time`); Windows opens in
/// threads of its own and comes back at once.
pub fn start_while(streams: Streams, tx: Sender<AudioChunk>, goes_on: &dyn Fn() -> bool) -> Result<Box<dyn CaptureBackend>, CaptureError> {
    #[cfg(windows)]
    {
        let _ = goes_on;
        windows::WindowsBackend::start(streams, tx).map(|b| Box::new(b) as Box<dyn CaptureBackend>)
    }
    #[cfg(target_os = "macos")]
    {
        macos::MacBackend::start(streams, tx, goes_on).map(|b| Box::new(b) as Box<dyn CaptureBackend>)
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = (streams, tx, goes_on);
        Err(CaptureError::Unsupported)
    }
}

/// Opens a capture with its system side (`open(true)`), else, for a call, without it (`open(false)`), so the
/// microphone still records; returns the stream and why the system side could not open (pure over `open`). A recording
/// never fails, or goes on silently without the other side, because of the system side alone: the reason is the
/// warning's (`health::system_side_problem`). A recording without this computer's sound (a voice note of the
/// microphone) never asks for the system side at all: a tap that is stuck would hold the microphone back with it.
pub fn open_keeping_mic<S, E: std::fmt::Display>(streams: Streams, mut open: impl FnMut(bool) -> Result<S, E>) -> Result<(S, Option<String>), E> {
    if !streams.system {
        return open(false).map(|stream| (stream, None));
    }
    match open(true) {
        Ok(stream) => Ok((stream, None)),
        Err(error) if streams.mic && streams.system => {
            let why = error.to_string();
            eprintln!("[echoledger] capture: the system side could not open ({why}); recording the microphone only");
            open(false).map(|stream| (stream, Some(why)))
        }
        Err(error) => Err(error),
    }
}

/// Why a call records the microphone alone once its system tap held the stream back ([`tap_held_back`]).
pub const TAP_GAVE_NOTHING: &str = "no audio came in while it was in the stream, so the microphone records alone";

/// Whether a call's stream that is being closed shows its system tap held the whole stream back (pure): it had the tap,
/// and not one packet came in [`super::devices::STALL_AFTER`] or more (the supervisor closes such a stream once
/// [`super::devices::FIRST_PACKET_WITHIN`] has passed). The streams after it then open without the tap, so the
/// microphone records and the warning says the other side isn't recorded, instead of nothing being recorded at all.
pub fn tap_held_back(with_tap: bool, streams: Streams, packets: u64, open_for: std::time::Duration) -> bool {
    with_tap && streams.mic && streams.system && packets == 0 && open_for >= super::devices::STALL_AFTER
}

/// Pure gate (unit-tested): WASAPI process loopback needs Windows build ≥ 20348 (all Windows 11).
pub const fn supports_process_loopback(build: u32) -> bool {
    build >= 20_348
}

/// What the app says on a Windows that has no per-app capture (Record page and Settings).
pub const WHOLE_SYSTEM_SENTENCE: &str = "This Windows version records all sound playing on this computer, not just the call";

/// Whether system audio here means everything playing on this computer (pure): below build 20348, or when the build
/// could not be read, the backend uses endpoint loopback (`WindowsBackend::start`).
pub const fn records_whole_system(build: Option<u32>) -> bool {
    match build {
        Some(build) => !supports_process_loopback(build),
        None => true,
    }
}

/// The sentence for a Windows build (pure): none where per-app capture works.
pub fn system_audio_note_for(build: Option<u32>) -> Option<&'static str> {
    records_whole_system(build).then_some(WHOLE_SYSTEM_SENTENCE)
}

/// The sentence for this computer: Windows below build 20348, or a recording that fell back to endpoint loopback
/// because process loopback failed. Never on a Mac, whose tap always leaves EchoLedger out.
pub fn system_audio_note() -> Option<&'static str> {
    #[cfg(windows)]
    {
        if windows::fell_back() { Some(WHOLE_SYSTEM_SENTENCE) } else { system_audio_note_for(windows::os_build()) }
    }
    #[cfg(not(windows))]
    {
        None
    }
}
