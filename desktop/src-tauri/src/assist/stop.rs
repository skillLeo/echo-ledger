//! The assistant as the menus say it (the menu bar icon's menu, the Dock's, the Mac menu bar's Call menu): what it is
//! doing now, the items that follow from it, and its Stop. One place decides, so no menu offers "Start" while a session
//! runs and every Stop ends it the same way ([`stop_assistant`]).

use std::sync::Mutex;
use std::time::Duration;

use tauri::{AppHandle, Manager};

/// What the assistant is doing now, for the menus.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Default, serde::Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Assistant {
    /// Nothing runs and no call is being recorded: Start Call Assistant…
    #[default]
    Off,
    /// A call is being recorded without the assistant: Get Help on This Call.
    Call,
    /// A prep waits for its meeting to start: the line, and Stop Waiting.
    Armed,
    /// A call's session runs with its card on the screen.
    Listening,
    /// A call's session runs with its card off the screen.
    CardHidden,
    /// A practice runs (no call, no recording).
    Practice,
    /// The relay connection dropped and is being tried again, the card on the screen.
    Reconnecting,
    /// The same with the card off the screen.
    ReconnectingCardHidden,
    /// This month's live minutes are used: the line, and Practice an Interview…
    NoMinutes,
}

/// What [`assistant_of`] decides from.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Facts {
    /// A session runs on this computer: whether it is a practice.
    pub practice: Option<bool>,
    /// The card is on the screen.
    pub card_shown: bool,
    /// The running session's relay connection is being tried again.
    pub reconnecting: bool,
    /// A prep waits for its meeting.
    pub armed: bool,
    /// The server said this month's live minutes are used.
    pub no_minutes: bool,
    /// A call is being recorded and the assistant may help on it (`live::button_shown`).
    pub call: bool,
}

/// The assistant's state (pure). A running session comes first, then a prep waiting, then the used minutes, then a call.
pub fn assistant_of(f: Facts) -> Assistant {
    match f.practice {
        Some(true) => Assistant::Practice,
        Some(false) if f.reconnecting && f.card_shown => Assistant::Reconnecting,
        Some(false) if f.reconnecting => Assistant::ReconnectingCardHidden,
        Some(false) if f.card_shown => Assistant::Listening,
        Some(false) => Assistant::CardHidden,
        None if f.armed => Assistant::Armed,
        None if f.no_minutes => Assistant::NoMinutes,
        None if f.call => Assistant::Call,
        None => Assistant::Off,
    }
}

/// The session whose relay connection is being tried again (its id), noted from its connection's events.
static RECONNECTING: Mutex<Option<String>> = Mutex::new(None);

/// The relay connection of session `id` dropped (`true`) or is back (`false`).
pub fn note_connection(id: &str, reconnecting: bool) {
    let mut noted = RECONNECTING.lock().unwrap_or_else(|p| p.into_inner());
    if reconnecting {
        *noted = Some(id.to_string());
    } else if noted.as_deref() == Some(id) {
        *noted = None;
    }
}

fn reconnecting(id: Option<&str>) -> bool {
    id.is_some() && RECONNECTING.lock().unwrap_or_else(|p| p.into_inner()).as_deref() == id
}

/// The month whose live minutes the server said are used (`actions::AutoHelpBudget`), as it names months.
fn this_month() -> String {
    chrono::Utc::now().format("%Y-%m").to_string()
}

/// What the assistant is doing now.
pub fn now(app: &AppHandle) -> Assistant {
    let state = app.state::<crate::AppState>();
    let session = state.assist.session_id();
    let flags = crate::ui_flags::cached(&state);
    let mode = state.capture.info().map(|i| i.mode);
    assistant_of(Facts {
        practice: state.assist.practice(),
        card_shown: crate::lifecycle::on_screen(app, crate::privacy::ASSIST),
        reconnecting: reconnecting(session.as_deref()),
        armed: state.assist.armed().iter().any(|a| a.waits(chrono::Utc::now())),
        no_minutes: !state.auto_help_budget.lock().unwrap_or_else(|p| p.into_inner()).may_start(&this_month()),
        call: super::live::button_shown(mode, super::enabled(&flags)),
    })
}

/// Whether the menus use the assistant's new name, "Call Assistant" (the `ca_names` flag; "Live Assist" without it).
pub fn names(app: &AppHandle) -> bool {
    crate::ui_flags::cached(&app.state::<crate::AppState>()).is_on("ca_names")
}

/// A menu's words, or any line the core says (`words::named`), with the assistant's name as the flag says (pure):
/// without `ca_names`, "Live Assist" as before. "Call Assistant" first, so "the Call Assistant card" is "the Live
/// Assist card".
pub fn named(words: &str, names: bool) -> String {
    if names {
        return words.to_string();
    }
    words
        .replace("Call Assistant", "Live Assist")
        .replace("Assistant Card", "Live Assist Card")
        .replace("Assistant card", "Live Assist card")
        .replace("assistant card", "Live Assist card")
}

/// One of the assistant's menu items: its id (an action the core runs, `native_menu::CORE_RUNS`, or a page's), its
/// words (a Mac's Title Case or Windows' sentence case, before translation) and whether it can be picked (a greyed one
/// is a line that says what is happening).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Item {
    pub id: &'static str,
    pub words: &'static str,
    pub enabled: bool,
}

/// Start Call Assistant…, and Get Help on This Call during a call: the window's Call Assistant page, the running
/// session's card, or a start on the call being recorded (`native_menu::CoreStep::Assistant`).
pub const START: &str = "action:live.startAssist";
/// Show or Hide Assistant Card (Show Practice Card in a practice).
pub const CARD: &str = "action:live.assistCard";
/// Stop Call Assistant, End Practice, or Stop Waiting for an armed prep ([`stop`]).
pub const STOP: &str = "action:live.stopAssist";
/// Practice an Interview… (the window's practice).
pub const PRACTICE: &str = "action:live.practice";
/// A greyed line's id: it is never picked.
pub const LINE: &str = "assist_line";

/// The assistant's items for the moment (pure), Mac (Title Case) or Windows (sentence case), in English: the menus put
/// them in the window's language ([`named`], then `words::tr`).
pub fn items(assistant: Assistant, macos: bool) -> Vec<Item> {
    let w = |mac: &'static str, win: &'static str| if macos { mac } else { win };
    let item = |id, words| Item { id, words, enabled: true };
    let line = |words| Item { id: LINE, words, enabled: false };
    match assistant {
        Assistant::Off => vec![item(START, "Start Call Assistant…")],
        Assistant::Call => vec![item(START, w("Get Help on This Call", "Get help on this call"))],
        Assistant::Armed => vec![line("Call Assistant is ready for your call"), item(STOP, w("Stop Waiting", "Stop waiting"))],
        Assistant::Listening => vec![
            line("Call Assistant is listening"),
            item(CARD, w("Hide Assistant Card", "Hide assistant card")),
            item(STOP, "Stop Call Assistant"),
        ],
        Assistant::CardHidden => vec![item(CARD, w("Show Assistant Card", "Show assistant card")), item(STOP, "Stop Call Assistant")],
        // A practice's card closing ends the practice (`live::hide_card`), so it is never offered hidden: Show brings it
        // forward, opened up.
        Assistant::Practice => vec![item(CARD, w("Show Practice Card", "Show practice card")), item(STOP, w("End Practice", "End practice"))],
        Assistant::Reconnecting | Assistant::ReconnectingCardHidden => vec![line("Call Assistant is reconnecting…"), item(STOP, "Stop Call Assistant")],
        Assistant::NoMinutes => vec![line("No live minutes left this month"), item(PRACTICE, w("Practice an Interview…", "Practice an interview…"))],
    }
}

/// Ends the assistant's session that runs. For now as the card's own end (`live::end`): the last turns go, the server
/// is told, and a recording the session started stops.
pub fn stop_assistant(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        if let Err(e) = super::live::end(&app).await {
            eprintln!("[echoledger] stopping the assistant: {e}");
        }
        refresh(&app);
    });
}

/// What the menus' Stop does.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Stopping {
    /// A session runs: it ends ([`stop_assistant`]); the preps waiting stay as they are.
    Session,
    /// No session: the preps waiting for their meetings stop waiting ([`stop_waiting_in`]).
    Waiting,
}

/// The menus' Stop (pure but for the preps it lets go): the session that runs or the start under way (it starts
/// nothing then), or with neither the preps that wait.
pub fn stop_in(registry: &super::Registry, starting: bool) -> Stopping {
    if registry.session_id().is_some() || starting {
        Stopping::Session
    } else {
        stop_waiting_in(registry);
        Stopping::Waiting
    }
}

/// The menus' Stop: the session that runs ([`stop_assistant`]), or with none a prep that waits for its meeting.
pub fn stop(app: &AppHandle) {
    match stop_in(&app.state::<crate::AppState>().assist, super::live::starting()) {
        Stopping::Session => stop_assistant(app),
        Stopping::Waiting => refresh(app),
    }
}

/// The preps whose waiting was stopped (Stop Waiting): arming them again (at start, a flag turned on) leaves them be.
static DISMISSED: Mutex<std::collections::BTreeSet<String>> = Mutex::new(std::collections::BTreeSet::new());

/// Whether Stop Waiting let this prep go.
pub fn dismissed(prep_id: &str) -> bool {
    DISMISSED.lock().unwrap_or_else(|p| p.into_inner()).contains(prep_id)
}

/// Stop Waiting: the preps armed for their meetings no longer offer the assistant when the call starts, and are not
/// armed again.
pub fn stop_waiting_in(registry: &super::Registry) {
    let let_go: Vec<String> = registry.armed().drain(..).map(|a| a.prep_id).collect();
    DISMISSED.lock().unwrap_or_else(|p| p.into_inner()).extend(let_go);
}

/// Show or Hide Assistant Card: the running session's card comes on the screen, opened up, or goes. A practice's card
/// is only brought forward (closing it would end the practice).
pub fn toggle_card(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let Some(practice) = state.assist.practice() else { return };
    if !practice && crate::lifecycle::on_screen(app, crate::privacy::ASSIST) {
        super::live::hide_card(app);
    } else {
        super::live::show_card(app);
    }
    refresh(app);
}

/// What the menus were last told ([`refresh`]): the status reads it, and never works it out itself (that waits for the
/// window lifecycle's lock, which a caller of the status may hold).
static SAID: Mutex<Assistant> = Mutex::new(Assistant::Off);

/// What the assistant was doing when the menus were last told.
pub fn said() -> Assistant {
    *SAID.lock().unwrap_or_else(|p| p.into_inner())
}

/// Looks again at what the assistant is doing; when it changed, the status goes out and the tray, the Dock and the menu
/// bar follow it. Called with no lock held: after a menu's pick, and every [`WATCH_TICK`].
pub fn refresh(app: &AppHandle) {
    let now = now(app);
    let before = std::mem::replace(&mut *SAID.lock().unwrap_or_else(|p| p.into_inner()), now);
    if before != now {
        crate::actions::emit_status(app);
    }
}

/// How often [`spawn_watch`] looks.
pub const WATCH_TICK: Duration = Duration::from_secs(1);

/// Keeps the menus in step with the assistant when nothing of ours changed it (a session started from the card, its
/// card closed, its connection dropped, a prep armed by its timer).
pub fn spawn_watch(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        loop {
            tokio::time::sleep(WATCH_TICK).await;
            refresh(&app);
        }
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    fn facts() -> Facts {
        Facts::default()
    }

    #[test]
    fn the_state_puts_a_running_session_first_then_a_waiting_prep_then_the_minutes_then_the_call() {
        assert_eq!(assistant_of(facts()), Assistant::Off);
        assert_eq!(assistant_of(Facts { call: true, ..facts() }), Assistant::Call);
        assert_eq!(assistant_of(Facts { call: true, no_minutes: true, ..facts() }), Assistant::NoMinutes);
        assert_eq!(assistant_of(Facts { call: true, no_minutes: true, armed: true, ..facts() }), Assistant::Armed);
        let running = Facts { practice: Some(false), call: true, armed: true, no_minutes: true, ..facts() };
        assert_eq!(assistant_of(running), Assistant::CardHidden);
        assert_eq!(assistant_of(Facts { card_shown: true, ..running }), Assistant::Listening);
        assert_eq!(assistant_of(Facts { card_shown: true, reconnecting: true, ..running }), Assistant::Reconnecting);
        assert_eq!(assistant_of(Facts { reconnecting: true, ..running }), Assistant::ReconnectingCardHidden, "the card's real place");
        assert_eq!(assistant_of(Facts { practice: Some(true), reconnecting: true, ..running }), Assistant::Practice);
    }

    fn words(assistant: Assistant, macos: bool) -> Vec<(&'static str, &'static str, bool)> {
        items(assistant, macos).into_iter().map(|i| (i.id, i.words, i.enabled)).collect()
    }

    #[test]
    fn every_state_has_its_items_and_none_says_start_while_a_session_runs() {
        assert_eq!(words(Assistant::Off, true), [(START, "Start Call Assistant…", true)]);
        assert_eq!(words(Assistant::Call, true), [(START, "Get Help on This Call", true)]);
        assert_eq!(words(Assistant::Call, false), [(START, "Get help on this call", true)]);
        assert_eq!(words(Assistant::Armed, true), [(LINE, "Call Assistant is ready for your call", false), (STOP, "Stop Waiting", true)]);
        assert_eq!(
            words(Assistant::Listening, true),
            [(LINE, "Call Assistant is listening", false), (CARD, "Hide Assistant Card", true), (STOP, "Stop Call Assistant", true)]
        );
        assert_eq!(words(Assistant::Listening, false)[1], (CARD, "Hide assistant card", true));
        assert_eq!(words(Assistant::CardHidden, true), [(CARD, "Show Assistant Card", true), (STOP, "Stop Call Assistant", true)]);
        assert_eq!(words(Assistant::Practice, true), [(CARD, "Show Practice Card", true), (STOP, "End Practice", true)]);
        assert_eq!(words(Assistant::Reconnecting, true), [(LINE, "Call Assistant is reconnecting…", false), (STOP, "Stop Call Assistant", true)]);
        assert_eq!(words(Assistant::NoMinutes, false), [(LINE, "No live minutes left this month", false), (PRACTICE, "Practice an interview…", true)]);
        for running in [Assistant::Listening, Assistant::CardHidden, Assistant::Practice, Assistant::Reconnecting, Assistant::Armed] {
            for macos in [true, false] {
                let items = items(running, macos);
                assert!(items.iter().all(|i| !i.words.starts_with("Start") && i.id != START), "{running:?}: no Start while it runs");
                assert!(items.iter().any(|i| i.id == STOP), "{running:?}: it can be stopped");
            }
        }
    }

    #[test]
    fn without_the_names_flag_the_menus_say_live_assist_as_before() {
        assert_eq!(named("Start Call Assistant…", false), "Start Live Assist…");
        assert_eq!(named("Hide Assistant Card", false), "Hide Live Assist Card");
        assert_eq!(named("Show assistant card", false), "Show Live Assist card");
        assert_eq!(named("Assistant card", false), "Live Assist card");
        assert_eq!(named("Call Assistant is listening", false), "Live Assist is listening");
        assert_eq!(named("The Call Assistant card couldn't be hidden.", false), "The Live Assist card couldn't be hidden.");
        assert_eq!(named("Hide Call Assistant Card", false), "Hide Live Assist Card");
        assert_eq!(named("Stop Call Assistant", true), "Stop Call Assistant");
        assert_eq!(named("End Practice", false), "End Practice");
    }

    #[test]
    fn a_reconnect_is_noted_for_its_own_session_only() {
        note_connection("s-reconnect", true);
        assert!(reconnecting(Some("s-reconnect")));
        assert!(!reconnecting(Some("s-other")));
        assert!(!reconnecting(None));
        note_connection("s-other", false);
        assert!(reconnecting(Some("s-reconnect")), "another session's connection says nothing of this one");
        note_connection("s-reconnect", false);
        assert!(!reconnecting(Some("s-reconnect")));
    }

    #[test]
    fn stop_ends_the_session_as_the_card_does_or_a_waiting_prep() {
        let code = include_str!("stop.rs");
        let body = &code[code.find("pub fn stop_assistant(").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("super::live::end(&app).await"), "the card's own end, for now");
        let stop = &code[code.find("pub fn stop(app: &AppHandle)").unwrap()..];
        let stop = &stop[..stop.find("\n}\n").unwrap()];
        assert!(stop.contains("Stopping::Session => stop_assistant(app)"));
        // The live connection's events say when it drops and comes back.
        let live = include_str!("live.rs");
        assert!(live.contains("AssistEvent::Reconnecting { .. } => {\n            super::stop::note_connection(id, true);"));
        assert!(live.contains("AssistEvent::Connected { .. } => {\n            super::stop::note_connection(id, false);"));
    }

    fn armed(prep_id: &str) -> crate::assist::live::Armed {
        let now = chrono::Utc::now();
        crate::assist::live::Armed { prep_id: prep_id.into(), title: "Kestrel Foods call".into(), at: now, armed_at: now, until: now + chrono::Duration::minutes(10), app: None, person: None }
    }

    #[test]
    fn stop_with_no_session_lets_the_waiting_preps_go_for_good() {
        let registry = crate::assist::Registry::default();
        registry.armed().extend([armed("prep-stop-1"), armed("prep-stop-2")]);
        assert_eq!(stop_in(&registry, true), Stopping::Session, "a start under way is stopped, the preps stay");
        assert_eq!(registry.armed().len(), 2);
        assert_eq!(stop_in(&registry, false), Stopping::Waiting);
        assert!(registry.armed().is_empty(), "only the waiting preps");
        assert!(dismissed("prep-stop-1") && dismissed("prep-stop-2") && !dismissed("prep-stop-3"));
        // Arming them again leaves them be.
        let live = include_str!("live.rs");
        let arm = &live[live.find("fn arm_later(app: &AppHandle, prep: Prep, at: DateTime<Utc>) {").unwrap()..];
        assert!(arm[..arm.find("let prep_id").unwrap()].contains("if super::stop::dismissed(&prep.id) {"));
    }

    #[test]
    fn stop_with_a_session_running_ends_that_and_leaves_the_waiting_preps() {
        let registry = crate::assist::Registry::default();
        let (outgoing, _rx) = tokio::sync::mpsc::unbounded_channel();
        let (stop_tx, _stop_rx) = tokio::sync::watch::channel(false);
        registry.begin(crate::assist::Running {
            id: "s-stop".into(),
            handle: crate::assist::client::AssistHandle::from_parts(outgoing, stop_tx),
            turns: Default::default(),
            card: crate::assist::card::Card::new(None, None),
            batch: crate::assist::card::TurnBatch::new(std::time::Instant::now()),
            budget: crate::assist::card::Budget { left_at_start: None, total: None, started: std::time::Instant::now() },
            controls: false,
            ready: false,
            help_queued: false,
            rewrites: None,
            plan_without_deeper: false,
            card_v2: false,
            marked: false,
            recording: None,
            started_recording: None,
            captions_were_on: false,
            practice: false,
            practice_begun: false,
            practice_asked: None,
            practice_kinds: false,
            practice_limit: None,
            practice_count: 0,
            started: std::time::Instant::now(),
            settings: Default::default(),
            prepared: None,
            watch: Default::default(),
            phone: crate::assist::Phone::default(),
        });
        registry.armed().push(armed("prep-stop-kept"));
        assert_eq!(stop_in(&registry, false), Stopping::Session);
        assert_eq!(registry.armed().len(), 1, "the prep waiting is left alone");
        assert!(!dismissed("prep-stop-kept"));
        assert_eq!(registry.session_id().as_deref(), Some("s-stop"), "stop_assistant ends it, as the card does");
    }

}
