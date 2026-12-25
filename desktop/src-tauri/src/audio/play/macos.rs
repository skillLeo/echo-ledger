//! A proof on a Mac: an IOProc of our own on the output device itself, by its id, so the sound never follows the system
//! to another device. The device is watched while it plays: which one is the default, whether it is alive, its rate, and
//! its data source (on some Macs the headphone jack is only another source of the speakers' device).

use std::ffi::c_void;
use std::ptr::NonNull;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU32, AtomicU64, Ordering};
use std::time::{Duration, Instant};

use objc2_core_audio::*;
use objc2_core_audio_types::{AudioBufferList, AudioStreamBasicDescription, AudioTimeStamp, kAudioFormatFlagIsBigEndian, kAudioFormatFlagIsFloat, kAudioFormatLinearPCM};

use super::clip::Clip;
use super::fill::{Order, Voice, fill};
use super::{Facts, LOOK_EVERY, Output, QUIET_AFTER, TAIL, Why};
use crate::audio::devices::STALL_AFTER;
use crate::audio::platform::macos::{address, default_output, describe_output, get_f64, get_u32, own_sound_left_out};

/// The slowest rate a device plays speech at (a Bluetooth headset in a call); anything below is a wrong answer.
const SLOWEST_RATE: u32 = 8_000;

/// The device a proof plays on, as it was when the gate let it through.
#[derive(Clone, Copy, Debug)]
struct Place {
    device: AudioObjectID,
    /// The source the headphones were told by; none for a device without sources.
    source: Option<u32>,
    rate: u32,
}

impl Place {
    /// Whether the sound still goes where it began, and no recording hears it.
    fn look(&self) -> Result<(), Why> {
        if !own_sound_left_out() {
            return Err(Why::InRecording);
        }
        // SAFETY: plain property reads of a device by its id; one that is gone answers with an error.
        let (alive, rate, source) = unsafe {
            (
                get_u32(self.device, kAudioDevicePropertyDeviceIsAlive, kAudioObjectPropertyScopeGlobal, None),
                get_f64(self.device, kAudioDevicePropertyNominalSampleRate),
                self.source.and_then(|_| get_u32(self.device, kAudioDevicePropertyDataSource, kAudioObjectPropertyScopeOutput, None)),
            )
        };
        let same = default_output() == Some(self.device) && alive == Some(1) && rate.map(|r| r as u32) == Some(self.rate) && source == self.source;
        if same { Ok(()) } else { Err(Why::Changed) }
    }
}

/// What the watch and the audio callback say to each other: atomics only, the callback never waits.
struct Shared {
    /// Silence from the next sample on.
    cut: AtomicBool,
    /// Goes quiet softly.
    hush: AtomicBool,
    /// Frames asked for since the last look that found everything in place; from `patience` on the sound goes quiet.
    unseen: AtomicU32,
    patience: u32,
    /// The last sample was handed over.
    over: AtomicBool,
    quiet: AtomicBool,
    /// Calls so far: a device that takes no sound stops counting.
    calls: AtomicU64,
    /// The callback is running now.
    inside: AtomicBool,
}

impl Shared {
    fn new(rate: u32) -> Self {
        let patience = (u64::from(rate) * QUIET_AFTER.as_millis() as u64 / 1000) as u32;
        Self {
            cut: AtomicBool::new(false),
            hush: AtomicBool::new(false),
            // Quiet until the first look after the start: a Bluetooth device can take a second to open.
            unseen: AtomicU32::new(patience),
            patience,
            over: AtomicBool::new(false),
            quiet: AtomicBool::new(true),
            calls: AtomicU64::new(0),
            inside: AtomicBool::new(false),
        }
    }

    /// What this call of `frames` frames does. `left_out`: no running recording takes in our own sound
    /// ([`own_sound_left_out`]).
    fn order(&self, frames: u32, left_out: bool) -> Order {
        let unseen = self.unseen.fetch_add(frames, Ordering::Relaxed);
        if self.cut.load(Ordering::SeqCst) || !left_out {
            Order::Cut
        } else if self.hush.load(Ordering::SeqCst) || unseen >= self.patience {
            Order::Hush
        } else {
            Order::Play
        }
    }

    /// A look found everything in place.
    fn seen(&self) {
        self.unseen.store(0, Ordering::Relaxed);
    }
}

/// The callback's own state; nothing else touches it while the IOProc exists.
struct Feed {
    piece: Vec<f32>,
    voice: Voice,
    shared: Arc<Shared>,
}

/// Core Audio asks for the next samples, on its real-time thread: no lock, no memory, no log.
unsafe extern "C-unwind" fn hand_over(
    _device: AudioObjectID,
    _now: NonNull<AudioTimeStamp>,
    _input: NonNull<AudioBufferList>,
    _input_time: NonNull<AudioTimeStamp>,
    output: NonNull<AudioBufferList>,
    _output_time: NonNull<AudioTimeStamp>,
    feed: *mut c_void,
) -> i32 {
    // SAFETY: the pointer given with this IOProc: a `Feed` that lives until the IOProc is destroyed ([`Open`]), and Core
    // Audio calls an IOProc one call after the other.
    let feed = unsafe { &mut *feed.cast::<Feed>() };
    feed.shared.inside.store(true, Ordering::SeqCst);
    // SAFETY: Core Audio's list for this call, `mNumberBuffers` long.
    let buffers = unsafe {
        let list = output.as_ref();
        std::slice::from_raw_parts(list.mBuffers.as_ptr(), list.mNumberBuffers as usize)
    };
    let frames = buffers.iter().find(|b| !b.mData.is_null() && b.mNumberChannels != 0).map_or(0, |b| b.mDataByteSize / 4 / b.mNumberChannels);
    let order = feed.shared.order(frames, own_sound_left_out());
    let filling = buffers.iter().map(|b| {
        let samples: &mut [f32] = if b.mData.is_null() {
            &mut []
        } else {
            // SAFETY: the buffer's own memory, ours to fill during this call; its format was checked ([`takes_floats`]), and
            // silence is the same bytes in any format.
            unsafe { std::slice::from_raw_parts_mut(b.mData.cast::<f32>(), b.mDataByteSize as usize / 4) }
        };
        (samples, b.mNumberChannels as usize)
    });
    fill(&mut feed.voice, &feed.piece, order, filling);
    feed.shared.over.store(feed.voice.over(&feed.piece), Ordering::SeqCst);
    feed.shared.quiet.store(feed.voice.is_quiet(), Ordering::SeqCst);
    feed.shared.calls.fetch_add(1, Ordering::Relaxed);
    feed.shared.inside.store(false, Ordering::SeqCst);
    0
}

/// Our IOProc, running on a device; dropped, it is silent, stopped and gone.
struct Open {
    device: AudioObjectID,
    proc_id: AudioDeviceIOProcID,
    feed: *mut Feed,
    shared: Arc<Shared>,
}

impl Open {
    fn start(device: AudioObjectID, rate: u32, piece: Vec<f32>) -> Result<Self, String> {
        let shared = Arc::new(Shared::new(rate));
        let feed = Box::into_raw(Box::new(Feed { piece, voice: Voice::new(rate), shared: shared.clone() }));
        let mut proc_id: AudioDeviceIOProcID = None;
        // SAFETY: `feed` stays alive as long as the IOProc (see `Drop`), and `proc_id` is written by the call.
        let status = unsafe { AudioDeviceCreateIOProcID(device, Some(hand_over), feed.cast(), NonNull::from(&mut proc_id)) };
        if status != 0 || proc_id.is_none() {
            // SAFETY: no IOProc was made, so nothing else holds it.
            drop(unsafe { Box::from_raw(feed) });
            return Err(format!("IOProc (OSStatus {status})"));
        }
        let open = Self { device, proc_id, feed, shared };
        // SAFETY: the IOProc made above, not started yet.
        unsafe { leave_microphone_off(device, proc_id) }?;
        // SAFETY: the same.
        let status = unsafe { AudioDeviceStart(device, proc_id) };
        if status == 0 { Ok(open) } else { Err(format!("start (OSStatus {status})")) }
    }
}

impl Drop for Open {
    fn drop(&mut self) {
        self.shared.cut.store(true, Ordering::SeqCst);
        // SAFETY: the device and the IOProc of `start`; a device that is gone answers with an error.
        let (destroyed, alive) = unsafe {
            AudioDeviceStop(self.device, self.proc_id);
            let destroyed = AudioDeviceDestroyIOProcID(self.device, self.proc_id) == 0;
            (destroyed, get_u32(self.device, kAudioDevicePropertyDeviceIsAlive, kAudioObjectPropertyScopeGlobal, None) == Some(1))
        };
        // A last call may still be running when these return.
        let waiting = Instant::now();
        while self.shared.inside.load(Ordering::SeqCst) && waiting.elapsed() < QUIET_AFTER {
            std::thread::sleep(Duration::from_millis(1));
        }
        // An IOProc that would not go could be called again: its state is kept then, rather than freed under it.
        if (destroyed || !alive) && !self.shared.inside.load(Ordering::SeqCst) {
            // SAFETY: made by `Box::into_raw` in `start`, and no call can come for it any more.
            drop(unsafe { Box::from_raw(self.feed) });
        }
    }
}

/// A headset can be one device for both ways (USB): an IOProc runs its microphone too unless told not to, and the
/// system would show the microphone in use for a sound that only plays. An error keeps the device closed.
///
/// # Safety
/// `proc_id` is an IOProc of `device` that has not started.
unsafe fn leave_microphone_off(device: AudioObjectID, proc_id: AudioDeviceIOProcID) -> Result<(), String> {
    let streams = address(kAudioDevicePropertyStreams, kAudioObjectPropertyScopeInput);
    let mut size = 0u32;
    // SAFETY: a plain size query.
    let status = unsafe { AudioObjectGetPropertyDataSize(device, NonNull::from(&streams), 0, std::ptr::null(), NonNull::from(&mut size)) };
    let count = size as usize / std::mem::size_of::<AudioObjectID>();
    if status != 0 || count == 0 {
        return Ok(()); // it records nothing
    }
    let proc_id = proc_id.ok_or("no IOProc")?;
    // `AudioHardwareIOProcStreamUsage` with one u32 for each stream, all 0 (off); in u64s for the pointer's alignment.
    let size = std::mem::offset_of!(AudioHardwareIOProcStreamUsage, mStreamIsOn) + count * std::mem::size_of::<u32>();
    let mut memory = vec![0u64; size.div_ceil(8)];
    let usage = memory.as_mut_ptr().cast::<AudioHardwareIOProcStreamUsage>();
    let selector = address(kAudioDevicePropertyIOProcStreamUsage, kAudioObjectPropertyScopeInput);
    // SAFETY: `memory` holds the struct and its `count` streams; the fields are written through the raw pointer.
    let status = unsafe {
        (&raw mut (*usage).mIOProc).write(NonNull::new_unchecked(proc_id as *mut c_void));
        (&raw mut (*usage).mNumberStreams).write(count as u32);
        AudioObjectSetPropertyData(device, NonNull::from(&selector), 0, std::ptr::null(), size as u32, NonNull::new_unchecked(usage.cast()))
    };
    if status == 0 { Ok(()) } else { Err(format!("its microphone would turn on (OSStatus {status})")) }
}

/// Whether every output stream of `device` takes 32-bit float samples, as the system mixes in; another format would
/// play noise.
fn takes_floats(device: AudioObjectID) -> bool {
    let streams = address(kAudioDevicePropertyStreams, kAudioObjectPropertyScopeOutput);
    let mut size = 0u32;
    // SAFETY: a size query, then a read into a buffer of that size.
    let ids = unsafe {
        if AudioObjectGetPropertyDataSize(device, NonNull::from(&streams), 0, std::ptr::null(), NonNull::from(&mut size)) != 0 {
            return false;
        }
        let mut ids: Vec<AudioObjectID> = vec![0; size as usize / std::mem::size_of::<AudioObjectID>()];
        if ids.is_empty() || AudioObjectGetPropertyData(device, NonNull::from(&streams), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::new_unchecked(ids.as_mut_ptr().cast())) != 0 {
            return false;
        }
        ids
    };
    ids.into_iter().all(|stream| {
        let selector = address(kAudioStreamPropertyVirtualFormat, kAudioObjectPropertyScopeGlobal);
        let mut size = std::mem::size_of::<AudioStreamBasicDescription>() as u32;
        // SAFETY: plain numbers, for which all zeros is a value.
        let mut format: AudioStreamBasicDescription = unsafe { std::mem::zeroed() };
        // SAFETY: a read into a struct of the size given.
        let status = unsafe { AudioObjectGetPropertyData(stream, NonNull::from(&selector), 0, std::ptr::null(), NonNull::from(&mut size), NonNull::from(&mut format).cast()) };
        let float = format.mFormatFlags & kAudioFormatFlagIsFloat != 0 && format.mFormatFlags & kAudioFormatFlagIsBigEndian == 0;
        status == 0 && format.mFormatID == kAudioFormatLinearPCM && float && format.mBitsPerChannel == 32
    })
}

/// The default output device open and silent: what lets the system know our process before a recording's tap is made
/// (`platform::macos::warm_up`).
pub struct Silence {
    _open: Open,
}

impl Silence {
    pub fn open(device: AudioObjectID) -> Result<Self, String> {
        Open::start(device, SLOWEST_RATE, Vec::new()).map(|open| Self { _open: open })
    }
}

/// The player's output on this Mac, made and used on the proof's own thread.
#[derive(Default)]
pub struct MacOutput {
    place: Option<Place>,
    open: Option<Open>,
    /// The callback's count at the last look, and since when it stands still.
    calls: Option<(u64, Instant)>,
    over_since: Option<Instant>,
}

impl Output for MacOutput {
    fn facts(&mut self) -> Facts {
        self.place = None;
        let mut facts = Facts { output: None, combined: false, whole_system: false, left_out: own_sound_left_out() };
        let Some(device) = default_output() else { return facts };
        let Some(described) = describe_output(device) else { return facts };
        // SAFETY: a plain property read.
        let rate = unsafe { get_f64(device, kAudioDevicePropertyNominalSampleRate) }.map_or(0, |rate| rate as u32);
        // The source the form was read from, so a jack pulled out since then is a change.
        self.place = Some(Place { device, source: described.data_source, rate });
        let combined = [kAudioDeviceTransportTypeAggregate, kAudioDeviceTransportTypeAutoAggregate, kAudioDeviceTransportTypeVirtual];
        facts.combined = described.transport.is_some_and(|kind| combined.contains(&kind));
        facts.output = Some(described.output);
        facts
    }

    fn open(&mut self, clip: &Clip) -> Result<(), String> {
        let place = self.place.ok_or("no output device")?;
        if place.rate < SLOWEST_RATE || !takes_floats(place.device) {
            return Err("a format it can't be given".into());
        }
        look_on_time();
        self.open = Some(Open::start(place.device, place.rate, clip.at_rate(place.rate))?);
        Ok(())
    }

    fn turn(&mut self) -> Result<bool, Why> {
        std::thread::sleep(LOOK_EVERY);
        let (Some(place), Some(open)) = (self.place, self.open.as_ref()) else { return Err(Why::NoSound) };
        place.look()?;
        open.shared.seen();
        let now = Instant::now();
        let calls = open.shared.calls.load(Ordering::Relaxed);
        match self.calls {
            Some((before, since)) if before == calls => {
                if now.saturating_duration_since(since) >= STALL_AFTER {
                    return Err(Why::NoSound);
                }
            }
            _ => self.calls = Some((calls, now)),
        }
        if !open.shared.over.load(Ordering::SeqCst) {
            return Ok(false);
        }
        Ok(now.saturating_duration_since(*self.over_since.get_or_insert(now)) >= TAIL)
    }

    fn close(&mut self, softly: bool) {
        let Some(open) = self.open.take() else { return };
        if softly {
            open.shared.hush.store(true, Ordering::SeqCst);
            // The fade comes with the device's next call; one that no longer calls is not waited for. Then the device
            // plays what it was given.
            let since = Instant::now();
            while !open.shared.quiet.load(Ordering::SeqCst) && since.elapsed() < QUIET_AFTER {
                std::thread::sleep(Duration::from_millis(1));
            }
            std::thread::sleep(LOOK_EVERY);
        } else {
            open.shared.cut.store(true, Ordering::SeqCst);
        }
    }
}

/// The proof's thread looks every few milliseconds: the system must not put its waits together with others', as it does
/// for an app in the background.
fn look_on_time() {
    // SAFETY: changes only the calling thread's own class.
    unsafe { libc::pthread_set_qos_class_self_np(libc::qos_class_t::QOS_CLASS_USER_INTERACTIVE, 0) };
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_sound_goes_quiet_by_itself_when_nobody_looks() {
        let shared = Shared::new(48_000);
        // Not one sample before the first look.
        assert_eq!(shared.order(480, true), Order::Hush);
        shared.seen();
        // 50 ms at 48 kHz are 2,400 frames, five calls of 10 ms.
        let orders: Vec<Order> = (0..6).map(|_| shared.order(480, true)).collect();
        assert_eq!(orders, [Order::Play, Order::Play, Order::Play, Order::Play, Order::Play, Order::Hush]);
        shared.seen();
        assert_eq!(shared.order(480, true), Order::Play);
        // A recording that takes in our own sound: silence at once, in this very call.
        assert_eq!(shared.order(480, false), Order::Cut);
        assert_eq!(shared.order(480, true), Order::Play);
        shared.hush.store(true, Ordering::SeqCst);
        assert_eq!(shared.order(480, true), Order::Hush);
        // Silence at once wins over everything.
        shared.cut.store(true, Ordering::SeqCst);
        shared.seen();
        assert_eq!(shared.order(480, true), Order::Cut);
    }

    #[test]
    fn the_audio_callback_never_waits_takes_memory_or_logs() {
        let code = include_str!("macos.rs");
        let body = &code[code.find("unsafe extern \"C-unwind\" fn hand_over(").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("fill(&mut feed.voice"));
        for word in ["lock(", "println!", "format!", "Vec", "vec!", "Box::", "String", ".send(", "sleep(", "get_u32(", "clone()"] {
            assert!(!body.contains(word), "{word} in the audio callback");
        }
    }
}
