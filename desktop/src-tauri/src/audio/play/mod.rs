//! A proof ("Hear it"): a short piece of an earlier recording, played by the core into the person's own headphones,
//! also while a call is being recorded. Three things hold whatever happens meanwhile:
//!
//! - The recording never has it. A Mac's tap leaves our process out once the system knows it (`platform::macos::warm_up`),
//!   Windows 11's loopback leaves it out by itself, and where neither can, nothing plays.
//! - Nobody else hears it. It plays only when headphones are certain ([`gate`]) and goes silent within about 50 ms when
//!   they are pulled out or the sound moves to another device.
//! - The caller hears once how it ended ([`End`]).
//!
//! From the core and never from a page: WebKit plays from a process of its own, which a Mac's recording takes in.
//! Only the sound of a recording is played here, never a private rule or a voice that reads one.

pub mod answers;
pub mod clip;
pub mod fill;
pub mod gate;
#[cfg(target_os = "macos")]
pub mod macos;
#[cfg(windows)]
pub mod windows;

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::thread::JoinHandle;
use std::time::Duration;

use serde::Serialize;

pub use answers::Answers;
pub use clip::Clip;
pub use gate::{Facts, Headphones, Why};

/// Whether the app plays proofs. Off: nothing here plays, and a recording opens exactly as it did before this module
/// (`platform::macos` asks before its warm-up). It goes on once the silence of the other side's track is measured on a
/// Mac and on Windows 11 (tests/private_sound.rs).
pub const ON: bool = false;

/// How often the player looks whether the sound still goes where it began.
pub const LOOK_EVERY: Duration = Duration::from_millis(15);
/// Without a look that found everything in place for this long, the sound goes quiet by itself: the system can hold up
/// the very question while a headset is being pulled out.
pub const QUIET_AFTER: Duration = Duration::from_millis(50);
/// What a device still holds when the last sample was handed over; closed earlier, it would cut the last word.
pub const TAIL: Duration = Duration::from_millis(200);

/// How a proof ended.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case", tag = "end", content = "why")]
pub enum End {
    /// Played to its last sample.
    Finished,
    /// [`stop`], or another proof took its place.
    Stopped,
    /// It could not play, or not to its end: the page shows its text.
    TextOnly(Why),
}

/// The output a proof plays on: the computer's (`macos`, `windows`), or a pretend one in the tests.
pub trait Output {
    /// What is known now, before anything opens; [`Output::open`] opens the very device these facts are about.
    fn facts(&mut self) -> Facts;
    fn open(&mut self, clip: &Clip) -> Result<(), String>;
    /// Waits for a moment ([`LOOK_EVERY`]) and looks: whether the piece is over, or why the sound must not go on.
    fn turn(&mut self) -> Result<bool, Why>;
    /// Silence, then the device is closed: `softly` over [`clip::FADE_MS`], else at once.
    fn close(&mut self, softly: bool);
}

/// Plays `clip` on `output` until it is over, stopped, or may not go on.
pub fn run(output: &mut impl Output, clip: &Clip, headphones: Headphones, stop: &AtomicBool) -> End {
    if stop.load(Ordering::SeqCst) {
        return End::Stopped;
    }
    if let Err(why) = gate::gate(&output.facts(), &headphones) {
        return End::TextOnly(why);
    }
    if let Err(error) = output.open(clip) {
        eprintln!("[echoledger] proof: the output did not open ({error}); it opens as text");
        output.close(false);
        return End::TextOnly(Why::NoSound);
    }
    let end = loop {
        if stop.load(Ordering::SeqCst) {
            break End::Stopped;
        }
        match output.turn() {
            Ok(false) => {}
            Ok(true) => break End::Finished,
            Err(why) => break End::TextOnly(why),
        }
    };
    output.close(end == End::Stopped);
    end
}

struct Playing {
    stop: Arc<AtomicBool>,
    thread: JoinHandle<()>,
}

type Done = Box<dyn FnOnce(End) + Send>;

/// Plays one proof at a time, each on a thread of its own.
#[derive(Default)]
pub struct Player(Mutex<Option<Playing>>);

impl Player {
    pub const fn new() -> Self {
        Self(Mutex::new(None))
    }

    /// Plays `clip` on the output `make` gives, made on the proof's own thread, and tells `done` once how it ended. A
    /// proof that still plays is stopped first: it goes quiet, closes and says so before this one opens. `done` may
    /// start the next one.
    pub fn play_on<O: Output>(&self, make: impl FnOnce() -> O + Send + 'static, clip: Clip, headphones: Headphones, done: impl FnOnce(End) + Send + 'static) {
        let message: Arc<Mutex<Option<Done>>> = Arc::new(Mutex::new(Some(Box::new(done))));
        let stop = Arc::new(AtomicBool::new(false));
        let (stopping, telling) = (stop.clone(), message.clone());
        let mut playing = self.0.lock().unwrap_or_else(|p| p.into_inner());
        let before = playing.take().map(|before| {
            before.stop.store(true, Ordering::SeqCst);
            before.thread
        });
        let thread = std::thread::Builder::new().name("el-audio-proof".into()).spawn(move || {
            // Told whatever happens to this thread: a page waits for it.
            let telling = TellsAnyway(telling);
            if let Some(before) = before {
                let _ = before.join();
            }
            tell(&telling.0, run(&mut make(), &clip, headphones, &stopping));
        });
        match thread {
            Ok(thread) => *playing = Some(Playing { stop, thread }),
            Err(error) => {
                // Told without the lock: `done` may ask for the next proof.
                drop(playing);
                eprintln!("[echoledger] proof: its thread did not start ({error})");
                tell(&message, End::TextOnly(Why::NoSound));
            }
        }
    }

    /// Stops the proof that plays, if one does; its message is [`End::Stopped`].
    pub fn stop(&self) {
        if let Some(playing) = self.0.lock().unwrap_or_else(|p| p.into_inner()).as_ref() {
            playing.stop.store(true, Ordering::SeqCst);
        }
    }
}

/// Says that there was no sound, unless how it ended was already said.
struct TellsAnyway(Arc<Mutex<Option<Done>>>);

impl Drop for TellsAnyway {
    fn drop(&mut self) {
        tell(&self.0, End::TextOnly(Why::NoSound));
    }
}

/// The message goes out once; there is none left for a second time.
fn tell(message: &Mutex<Option<Done>>, end: End) {
    let done = message.lock().unwrap_or_else(|p| p.into_inner()).take();
    if let Some(done) = done {
        done(end);
    }
}

#[cfg(target_os = "macos")]
type SystemOutput = macos::MacOutput;
#[cfg(windows)]
type SystemOutput = windows::WindowsOutput;
#[cfg(not(any(windows, target_os = "macos")))]
type SystemOutput = NoOutput;

/// A system the app has no output for: every proof opens as text.
#[cfg(not(any(windows, target_os = "macos")))]
#[derive(Default)]
pub struct NoOutput;

#[cfg(not(any(windows, target_os = "macos")))]
impl Output for NoOutput {
    fn facts(&mut self) -> Facts {
        Facts { output: None, combined: false, whole_system: false, left_out: true }
    }

    fn open(&mut self, _clip: &Clip) -> Result<(), String> {
        Err("no output on this system".into())
    }

    fn turn(&mut self) -> Result<bool, Why> {
        Err(Why::NoSound)
    }

    fn close(&mut self, _softly: bool) {}
}

static PLAYER: Player = Player::new();

/// What is known now of this computer's output and of the running recording (asks the system: off the async runtime).
pub fn facts() -> Facts {
    SystemOutput::default().facts()
}

/// Whether a proof could play now, else why it opens as text: what "Hear it" shows before it is pressed. `answers`: what the
/// person said of their own devices.
pub fn could_play(answers: Answers) -> Result<(), Why> {
    if !ON {
        return Err(Why::Off);
    }
    gate::gate(&facts(), &Headphones::Certain(answers))
}

/// Plays a proof into the headphones; `done` hears once how it ended.
pub fn play(clip: Clip, answers: Answers, done: impl FnOnce(End) + Send + 'static) {
    if !ON {
        return done(End::TextOnly(Why::Off));
    }
    play_even_off(clip, Headphones::Certain(answers), done);
}

/// [`play`] without asking [`ON`]: for the measuring test, which runs before the app may play. The gate holds here too.
pub fn play_even_off(clip: Clip, headphones: Headphones, done: impl FnOnce(End) + Send + 'static) {
    PLAYER.play_on(SystemOutput::default, clip, headphones, done);
}

/// Stops the proof that plays, if one does.
pub fn stop() {
    PLAYER.stop();
}
