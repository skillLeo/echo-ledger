//! A proof on Windows: a shared-mode stream on the default output, opened by its id, so the sound never follows the
//! system to another device. Windows 11's process loopback leaves our whole process out of a recording by itself; where
//! a recording takes everything the computer plays, the gate lets nothing through.

use std::time::Instant;

use wasapi::{AudioClient, AudioRenderClient, DeviceEnumerator, Direction, Handle, Role, SampleType, StreamMode, WaveFormat, initialize_mta};

use super::clip::Clip;
use super::fill::{Order, Voice, fill};
use super::{Facts, LOOK_EVERY, Output, TAIL, Why};
use crate::audio::devices::STALL_AFTER;
use crate::audio::platform;
use crate::audio::types::TARGET_RATE;

/// Whether a recording made now, or the one that runs, takes everything this computer plays: below Windows build 20348,
/// after a fall back to it, or in a debug build told to record that way.
fn whole_system() -> bool {
    platform::system_audio_note().is_some() || platform::windows::forced_windows_10()
}

struct Open {
    client: AudioClient,
    event: Handle,
    render: AudioRenderClient,
    piece: Vec<f32>,
    voice: Voice,
    /// When the device last asked for sound.
    asked: Instant,
}

impl Open {
    fn start(device: &wasapi::Device, clip: &Clip) -> Result<Self, String> {
        // Windows brings it to the device's own rate and channels.
        let format = WaveFormat::new(32, 32, &SampleType::Float, TARGET_RATE as usize, 1, None);
        let mode = StreamMode::EventsShared { autoconvert: true, buffer_duration_hns: 0 };
        let mut client = device.get_iaudioclient().map_err(|e| e.to_string())?;
        client.initialize_client(&format, &Direction::Render, &mode).map_err(|e| e.to_string())?;
        // Windows lowers every other sound while a call runs, which is when a proof is asked for: this one keeps its level.
        let _ = client.get_audiosessioncontrol().and_then(|session| session.set_ducking_preference(true));
        let event = client.set_get_eventhandle().map_err(|e| e.to_string())?;
        let render = client.get_audiorenderclient().map_err(|e| e.to_string())?;
        let mut open = Self { client, event, render, piece: clip.samples().to_vec(), voice: Voice::new(TARGET_RATE), asked: Instant::now() };
        // The first buffer is silent: the piece begins after the first look with the device open.
        open.write(Order::Hush)?;
        open.client.start_stream().map_err(|e| e.to_string())?;
        Ok(open)
    }

    /// Fills what the device has room for (about 20 ms at most, so little is on its way when the sound must end).
    fn write(&mut self, order: Order) -> Result<(), String> {
        let frames = self.client.get_available_space_in_frames().map_err(|e| e.to_string())? as usize;
        let mut samples = vec![0.0f32; frames];
        fill(&mut self.voice, &self.piece, order, std::iter::once((samples.as_mut_slice(), 1)));
        let bytes: Vec<u8> = samples.iter().flat_map(|s| s.to_le_bytes()).collect();
        self.render.write_to_device(frames, &bytes, None).map_err(|e| e.to_string())
    }
}

/// The player's output on this computer, made and used on the proof's own thread.
#[derive(Default)]
pub struct WindowsOutput {
    enumerator: Option<DeviceEnumerator>,
    /// The device the facts were read of, by its id.
    device: Option<String>,
    open: Option<Open>,
    over_since: Option<Instant>,
}

impl WindowsOutput {
    fn default_id(&self) -> Option<String> {
        self.enumerator.as_ref()?.get_default_device_for_role(&Direction::Render, &Role::Console).ok()?.get_id().ok()
    }
}

impl Output for WindowsOutput {
    fn facts(&mut self) -> Facts {
        // Already initialized on this thread is fine; anything else surfaces on the next call.
        let _ = initialize_mta();
        self.enumerator = DeviceEnumerator::new().ok();
        let before = self.default_id();
        let output = platform::output_device();
        // The description asks for the default device itself: it is this one's only if nothing changed meanwhile.
        self.device = self.default_id().filter(|id| before.as_ref() == Some(id));
        Facts { output: output.filter(|_| self.device.is_some()), combined: false, whole_system: whole_system(), left_out: true }
    }

    fn open(&mut self, clip: &Clip) -> Result<(), String> {
        let (Some(enumerator), Some(id)) = (self.enumerator.as_ref(), self.device.as_ref()) else { return Err("no output device".into()) };
        let device = enumerator.get_device(id).map_err(|e| e.to_string())?;
        self.open = Some(Open::start(&device, clip)?);
        Ok(())
    }

    fn turn(&mut self) -> Result<bool, Why> {
        let now = self.default_id();
        let Some(open) = self.open.as_mut() else { return Err(Why::NoSound) };
        if whole_system() {
            return Err(Why::WholeSystem);
        }
        if now.is_none() || now != self.device {
            return Err(Why::Changed);
        }
        if open.event.wait_for_event(LOOK_EVERY.as_millis() as u32).is_err() {
            // The device didn't ask: one that is gone answers this with an error, one that says nothing for long is dead.
            open.client.get_current_padding().map_err(|_| Why::Changed)?;
            return if open.asked.elapsed() >= STALL_AFTER { Err(Why::NoSound) } else { Ok(false) };
        }
        open.asked = Instant::now();
        // A headset pulled out takes its device with it: writing to it fails.
        open.write(Order::Play).map_err(|_| Why::Changed)?;
        if !open.voice.over(&open.piece) {
            return Ok(false);
        }
        Ok(self.over_since.get_or_insert_with(Instant::now).elapsed() >= TAIL)
    }

    fn close(&mut self, softly: bool) {
        let Some(mut open) = self.open.take() else { return };
        if softly && open.event.wait_for_event(LOOK_EVERY.as_millis() as u32).is_ok() && open.write(Order::Hush).is_ok() {
            // What was already on its way, and the fade behind it.
            std::thread::sleep(2 * LOOK_EVERY);
        }
        // Drops what the device was given and has not played.
        let _ = open.client.stop_stream();
    }
}
