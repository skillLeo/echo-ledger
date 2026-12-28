//! Live Assist (v1.9 Phase L, docs/API_ASSIST.md 1.9.0-g): text-only help on screen while the other person talks. The
//! relay's messages ([`protocol`]), what waits for the relay ([`outbox`]), the WebSocket client ([`client`]), the
//! server side of a session ([`session`]), the card's messages and the turns for the server ([`card`]), and the session
//! as the app runs it ([`live`]: start, end, the card window, scheduling). A session starts only while the server's
//! `live_assist` flag is on for this person, and one that runs stops when the flag turns off.

use std::sync::Mutex;

pub mod card;
pub mod client;
pub mod http;
pub mod live;
#[cfg(test)]
mod of_its_recording;
pub mod outbox;
pub mod prep;
pub mod project;
pub mod protocol;
pub mod screen_help;
pub mod session;
pub mod setup_check;
pub mod stop;
pub mod turns;
pub mod voice_note;

/// The relay host's pins from the last config (`relay_pins`, contract 1.9.0-g), never the server's own `pins`; empty
/// before the first config or from a server without them, which refuses the connection.
pub fn relay_pins(config: Option<&crate::net::models::ServerConfig>) -> Vec<String> {
    config.map(|c| c.relay_pins.clone()).unwrap_or_default()
}

/// Whether Live Assist may run for this person: the server's `live_assist` flag (contract 2.0.0-a), never decided here.
pub fn enabled(flags: &crate::ui_flags::UiFlags) -> bool {
    flags.is_on("live_assist")
}

/// Starts a session's relay connection, only while `live_assist` is on; `None` otherwise.
pub fn start(
    flags: &crate::ui_flags::UiFlags,
    grant: client::RelayGrant,
    refresh: client::Refresh,
    on_event: impl Fn(client::AssistEvent) + Send + Sync + 'static,
) -> Option<client::AssistHandle> {
    enabled(flags).then(|| client::spawn(grant, refresh, client::Policy::default(), on_event))
}

/// The session that runs on this computer, if any (one at a time, as the server allows): its server id, its relay
/// connection, its turns, the card's side and the turns waiting for the server; and the prep armed for a meeting.
#[derive(Default)]
pub struct Registry {
    running: Mutex<Option<Running>>,
    armed: Mutex<Vec<live::Armed>>,
    /// A start answered `session_active`: what it turned on, waiting for "End it and start this one" or "Keep running".
    pending: Mutex<Option<live::Attempt>>,
}

/// One running session.
pub struct Running {
    pub id: String,
    pub handle: client::AssistHandle,
    pub turns: turns::TurnFeeder,
    pub card: card::Card,
    pub batch: card::TurnBatch,
    pub budget: card::Budget,
    /// The relay takes the answer controls of 1.9.0-s (`natural`, `thinking`, `detailed`, `humanize`): its `ready`
    /// carried `thinking`. Until then they are never sent (an older relay refuses the whole frame).
    pub controls: bool,
    /// The relay has said `ready` on this session (until then what the card sends waits in the connection's outbox).
    pub ready: bool,
    /// A Help me now waits for the relay to be ready: another one before then is not queued again.
    pub help_queued: bool,
    /// The rewrites the relay takes (its `ready.rewrites`, 1.9.0-t); none from an older relay.
    pub rewrites: Option<Vec<String>>,
    /// The plan has no Go deeper (Free on a relay that says the plan's limits, [`protocol::Ready::plan_without_deeper`]):
    /// card v2's Go deeper still goes, as the `deeper` rewrite, and the relay answers with the plan's line.
    pub plan_without_deeper: bool,
    /// Card v2 is on for this session (`ca_card_v2`): it tints key words, so it may ask the relay to mark them.
    pub card_v2: bool,
    /// The relay was asked to mark key words (card v2, and its `ready.key_words`): every settings send says `marked`.
    pub marked: bool,
    /// The recording this session is for (its `client_ref`): it hears the words of that one alone, and ends with it. None for a
    /// practice, which hears its own microphone.
    pub recording: Option<String>,
    /// The recording this session started (its `client_ref`); none when the person's own recording was running.
    pub started_recording: Option<String>,
    /// Live captions were on before the session turned them on.
    pub captions_were_on: bool,
    /// A practice (no call, no recording): it ends when its card closes.
    pub practice: bool,
    /// Practice asked the relay for its first question (`practice_next` after the first `ready`, V23-08): a resumed
    /// connection never asks again.
    pub practice_begun: bool,
    /// The `seq` of the practice's `practice_next` still waiting for its question (none once it came, or before it
    /// left): an error that answers it lets the card ask again.
    pub practice_asked: Option<u64>,
    /// The relay takes the beginner practice (V23-23: its `ready.features` has `prep` and `practice_feedback`): the card
    /// picks the level and asks the first question, and Me's answers get feedback.
    pub practice_kinds: bool,
    /// How many questions this practice asks at most (Practice these again); none: as many as the relay has.
    pub practice_limit: Option<u32>,
    /// The new questions asked so far (a Try again is the same question).
    pub practice_count: u32,
    /// When the session started on this computer: a practice's answers and questions are timed from it, so the report
    /// puts each answer after its question (its run opens a moment later).
    pub started: std::time::Instant,
    /// The settings as the person chose them, whole: every change sends all of them (`context_update` replaces), as
    /// the relay takes them ([`live::for_relay`]).
    pub settings: protocol::Settings,
    /// Get ready's preparation as `context_update.prep`, sent once the relay's `ready` says it takes it; none without a
    /// ready prep, or once sent.
    pub prepared: Option<Box<protocol::ContextUpdate>>,
    /// The card's lines for the other side unheard, the connection down and headphones (V23-27).
    pub watch: live::Watch,
    /// Show on my phone (V23-33): whether the relay takes it and whether the person turned it on.
    pub phone: Phone,
}

impl Running {
    /// Whether the words of `recording` are this session's: the call it is for, or, for a practice, its own microphone. Two
    /// recordings can stand beside each other, one still being finished as the next one begins.
    pub fn hears(&self, recording: &str) -> bool {
        if self.practice { recording == crate::stt::shared::PRACTICE_RUN } else { self.recording.as_deref() == Some(recording) }
    }
}

/// Show on my phone on a running session (V23-33): the relay's `ready.features` lists `companion` (`takes`), and the
/// person offered the session to their phone (`on`), so a relay that lost it (`ready` with `resumed: false`) hears the
/// offer again.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Phone {
    pub takes: bool,
    pub on: bool,
}

/// What is left of a session that was taken out: its id and the turns that still wait for the server.
#[derive(Debug)]
pub struct Taken {
    pub id: String,
    pub rows: Vec<card::TurnRow>,
    /// [`Running::recording`].
    pub recording: Option<String>,
    pub started_recording: Option<String>,
    pub captions_were_on: bool,
    /// It was a practice: its end leaves recordings and captions alone (one that started meanwhile is the person's).
    pub practice: bool,
}

/// What one caption line gives the app: the card's message, and whether a batch of turns should go now.
#[derive(Debug, Default)]
pub struct Line {
    pub card: Option<serde_json::Value>,
    pub flush: bool,
}

impl Registry {
    fn lock(&self) -> std::sync::MutexGuard<'_, Option<Running>> {
        self.running.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// What a start answered `session_active` turned on, while the card asks.
    pub fn pending(&self) -> std::sync::MutexGuard<'_, Option<live::Attempt>> {
        self.pending.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The preps armed for their meetings, one entry per prep.
    pub fn armed(&self) -> std::sync::MutexGuard<'_, Vec<live::Armed>> {
        self.armed.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// A new running session; one that ran before is stopped.
    pub fn begin(&self, running: Running) {
        if let Some(old) = self.lock().replace(running) {
            old.handle.stop();
        }
    }

    /// The running session's id and connection.
    pub fn current(&self) -> Option<(String, client::AssistHandle)> {
        self.lock().as_ref().filter(|r| r.handle.is_running()).map(|r| (r.id.clone(), r.handle.clone()))
    }

    /// How long the running practice has run (ms); none when no practice runs. Its words are timed from its start.
    pub fn practice_ms(&self) -> Option<u64> {
        self.lock().as_ref().filter(|r| r.practice).map(|r| r.started.elapsed().as_millis() as u64)
    }

    /// Whether the running session is a practice; none when none runs.
    pub fn practice(&self) -> Option<bool> {
        self.lock().as_ref().map(|r| r.practice)
    }

    /// The running practice's id (its speech token's session); none for a call's session, or none.
    pub fn practice_id(&self) -> Option<String> {
        self.lock().as_ref().filter(|r| r.practice).map(|r| r.id.clone())
    }

    /// The running session's id, also while its connection is down.
    pub fn session_id(&self) -> Option<String> {
        self.lock().as_ref().map(|r| r.id.clone())
    }

    /// Works on the running session `id` (none when another one runs, or none at all).
    pub fn with<T>(&self, id: &str, f: impl FnOnce(&mut Running) -> T) -> Option<T> {
        self.lock().as_mut().filter(|r| r.id == id).map(f)
    }

    /// Works on whichever session runs.
    pub fn with_current<T>(&self, f: impl FnOnce(&mut Running) -> T) -> Option<T> {
        self.lock().as_mut().map(f)
    }

    /// [`Registry::take`] for a practice only (its card closed): none when a call's session runs, which goes on.
    pub fn take_practice(&self) -> Option<Taken> {
        self.take_if(|r| r.practice)
    }

    /// [`Registry::take`] for the session of `recording` only, which ended: another recording's goes on, and so does a
    /// practice, which records nothing.
    pub fn take_call(&self, recording: &str) -> Option<Taken> {
        self.take_if(|r| !r.practice && r.recording.as_deref() == Some(recording))
    }

    /// [`Registry::take`] for a call's session whose recording is not the one `running` now.
    pub fn take_call_beside(&self, running: Option<&str>) -> Option<Taken> {
        self.take_if(|r| !r.practice && r.recording.as_deref() != running)
    }

    /// [`Registry::take`] for the session `id` only (its own end): none when another one runs.
    pub fn take_session(&self, id: &str) -> Option<Taken> {
        self.take_if(|r| r.id == id)
    }

    /// Stops the session's connection and forgets it: its id and the turns that still wait.
    pub fn take(&self) -> Option<Taken> {
        self.take_if(|_| true)
    }

    /// [`Registry::take`] when the running session is one `which` picks: taken under one lock, so only once.
    fn take_if(&self, which: impl FnOnce(&Running) -> bool) -> Option<Taken> {
        let mut guard = self.lock();
        if !guard.as_ref().is_some_and(which) {
            return None;
        }
        guard.take().map(|mut running| {
            running.handle.stop();
            let mut rows = Vec::new();
            while !running.batch.is_empty() {
                rows.extend(running.batch.take(std::time::Instant::now()));
            }
            Taken { id: running.id, rows, recording: running.recording, started_recording: running.started_recording, captions_were_on: running.captions_were_on, practice: running.practice }
        })
    }

    /// Whether the session that runs is the one of `recording` ([`Running::hears`]).
    pub fn hears(&self, recording: &str) -> bool {
        self.lock().as_ref().is_some_and(|r| r.hears(recording))
    }

    /// A live captions partial of `recording`, for its own session alone: the relay hears the other person's ([`turns`]); the card hears both.
    pub fn heard_partial(&self, recording: &str, channel: crate::audio::types::Channel, text: &str) -> Line {
        let mut running = self.lock();
        let Some(running) = running.as_mut().filter(|r| r.hears(recording)) else { return Line::default() };
        let heard = running.turns.hear_partial(channel, text, std::time::Instant::now());
        if let Some(message) = heard.relay {
            running.handle.send(message);
        }
        let card = heard.card.map(|turn| card::turn_message(&turn));
        if let Some(message) = &card {
            running.card.record(message);
        }
        Line { card, flush: false }
    }

    /// A live captions final turn of `recording`, on its clock, for its own session alone: to the relay (the microphone's as context), the card and
    /// the batch for the server.
    pub fn heard_final(&self, recording: &str, channel: crate::audio::types::Channel, text: &str, start_ms: u64, end_ms: u64) -> Line {
        let mut running = self.lock();
        let Some(running) = running.as_mut().filter(|r| r.hears(recording)) else { return Line::default() };
        let heard = running.turns.hear_final(channel, text, start_ms, end_ms);
        if let Some(message) = heard.relay {
            running.handle.send(message);
        }
        let Some(turn) = heard.card else { return Line::default() };
        let flush = card::TurnRow::of(&running.id, &turn).is_some_and(|row| running.batch.push(row));
        let message = card::turn_message(&turn);
        running.card.record(&message);
        Line { card: Some(message), flush }
    }

    /// A final turn sent before was the echo of the other side's (`stt::echo`): it no longer goes to the server with the
    /// session's turns if it still waits. What the relay and the card were sent stays.
    pub fn unheard_final(&self, recording: &str, channel: crate::audio::types::Channel, text: &str) {
        let mut running = self.lock();
        let Some(running) = running.as_mut().filter(|r| r.hears(recording)) else { return };
        let word = if channel == crate::audio::types::Channel::Mic { "me" } else { "other" };
        running.batch.withdraw(word, text);
    }

    /// Stops the session and forgets it; true when one ran.
    pub fn stop(&self) -> bool {
        self.take().is_some()
    }

    /// One look at both channels' levels for the running session (V23-25): `me_speaking` and the early start go to the
    /// relay when due ([`turns::TurnFeeder::tick`]). When `me_speaking` off goes and a new question's answer may wait
    /// off the card, the card's `me_stopped` comes back for its window ([`card::Card::me_stopped`]).
    pub fn tick_speech(&self, now: std::time::Instant, wall_ms: u64, mic: Option<f32>, system: Option<f32>, headphones: bool) -> Option<serde_json::Value> {
        let mut running = self.lock();
        let running = running.as_mut()?;
        let mut stopped = None;
        for message in running.turns.tick(now, wall_ms, mic, system, headphones) {
            if matches!(message, protocol::ClientMessage::MeSpeaking { on: false }) {
                stopped = running.card.me_stopped();
            }
            running.handle.send(message);
        }
        stopped
    }

    /// The other side's last voiced moment on the wall clock, for `e2e_ms` ([`turns::e2e_ms`]).
    pub fn other_voiced_wall_ms(&self) -> Option<u64> {
        self.lock().as_ref().and_then(|r| r.turns.speech.other_voiced_wall_ms())
    }
}

/// How often the levels are looked at during a session (V23-25): the early start's 150-250 ms and `me_speaking`'s
/// 300 ms need about this.
pub const SPEECH_TICK: std::time::Duration = std::time::Duration::from_millis(50);
/// How often whether headphones are in use is read again (the output device: a headset or earbuds).
pub const HEADPHONES_EVERY: std::time::Duration = std::time::Duration::from_secs(5);
/// How often the loop looks for a session while none runs (it never wakes every 50 ms all day).
pub const IDLE_TICK: std::time::Duration = std::time::Duration::from_secs(1);

/// How long the loop sleeps before its next look (pure): [`SPEECH_TICK`] during a session, [`IDLE_TICK`] otherwise.
pub fn speech_sleep(session: bool) -> std::time::Duration {
    if session { SPEECH_TICK } else { IDLE_TICK }
}

/// [`Registry::tick_speech`], and nothing once the person wants the call gone ([`live::unwanted`]): the early start sends its open
/// sentence once more.
pub(crate) fn look_at_speech(state: &crate::AppState, now: std::time::Instant, wall_ms: u64, mic: Option<f32>, system: Option<f32>, headphones: bool) -> Option<serde_json::Value> {
    if live::helps_unwanted(state) {
        return None;
    }
    state.assist.tick_speech(now, wall_ms, mic, system, headphones)
}

/// Looks at the levels every [`SPEECH_TICK`] while a session runs (and does nothing otherwise): the other side's real
/// silence for the partials and the early start, and whether the person speaks.
pub fn spawn_speech(app: tauri::AppHandle) {
    use tauri::Manager;
    tauri::async_runtime::spawn(async move {
        let mut headphones = (false, None::<std::time::Instant>);
        let mut warm = false;
        let mut session = false;
        loop {
            tokio::time::sleep(speech_sleep(session)).await;
            let state = app.state::<crate::AppState>();
            session = state.assist.session_id().is_some();
            // The card stays built for the whole session (a hidden card comes back at once).
            if let Some(keep) = crate::lifecycle::card_warm_change(warm, session) {
                warm = keep;
                crate::lifecycle::keep_card_warm(&app, keep);
            }
            if !session {
                headphones.1 = None;
                continue;
            }
            let now = std::time::Instant::now();
            if headphones.1.is_none_or(|at| now.saturating_duration_since(at) >= HEADPHONES_EVERY) {
                // The device listing can take a moment: off the async runtime.
                let found = tauri::async_runtime::spawn_blocking(crate::audio::devices::headphones_now).await.unwrap_or(false);
                headphones = (found, Some(now));
            }
            let wall = crate::stt::now_ms();
            let [mic, system] = state.capture.levels_between(wall.saturating_sub(100), wall);
            if let Some(stopped) = look_at_speech(&state, now, wall, mic, system, headphones.0) {
                live::emit(&app, &stopped);
            }
        }
    });
}
