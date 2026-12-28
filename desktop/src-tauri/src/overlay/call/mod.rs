//! The call window (label [`CALL`]) and the small bar that stands in for it once it is closed ([`BAR`]). Both are built
//! hidden as a call's recording starts, come on without taking the keyboard, and are left out of screen shares like the
//! captions (`privacy::KNOWN`).
//!
//! The X closes the window, never the recording: the page empties, the window lets clicks through and, on a Mac, is
//! see-through. It is never `hide()`n: what is on the screen belongs to the privacy service, which would bring a hidden
//! window back. [`state`] says what shows, [`place`] where, [`crash`] what happens when the page dies or hangs.
//!
//! During a call no window is built anew when its page can be loaded again: on Windows building one holds the app's main
//! thread until WebView2 answers. Where it has to be, the computer is calm first (`page_life::wait_for_calm`), and the
//! building has an end ([`limit`]).
//!
//! Everything here follows one task ([`follow`]): whatever happens is noted under the lock ([`note`]), and the task then
//! makes the screen what the note says. So twenty quick closes and opens end where the last one says, and no lock is
//! held while something waits for the main thread (`main_thread`).

pub mod crash;
pub mod goal;
#[cfg(windows)]
pub mod limit;
#[cfg(target_os = "macos")]
mod mac;
pub mod place;
pub mod state;

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Mutex, MutexGuard};
use std::time::{Duration, Instant};

use serde::{Deserialize, Serialize};
use tauri::webview::PageLoadEvent;
use tauri::{AppHandle, Emitter, EventId, Listener, Manager, Runtime, WebviewUrl, WebviewWindow, WebviewWindowBuilder, WindowEvent};
use tokio::sync::Notify;

use super::compact::{self, FloatSpot, Rect};
use super::geometry::WorkArea;
use crate::privacy::share::{Pinned, ShareLine};
use crash::{Bar, Fault, Step, Watch};
use state::{Call, Event, Recording, Shows, Why};

/// The call window.
pub const CALL: &str = "call";
/// The small bar: "Window closed. Recording continues."
pub const BAR: &str = "call-bar";
pub const WINDOWS: [&str; 2] = [CALL, BAR];

/// The switch, decided by the server (`ui_flags`; [`follow_flag`]). Off, nothing listens, nothing is built, and the app is
/// what it was.
pub const FLAG: &str = "md_window";

/// The page draws itself or, told false, nothing (`call:show`).
pub const SHOW_EVENT: &str = "call:show";
/// What the small bar says (`call:bar`, [`state::BarNews`]).
pub const BAR_EVENT: &str = "call:bar";
/// "Are you alive?" (`call:ask`), answered with [`Does::Alive`].
pub const ASK_EVENT: &str = "call:ask";
/// Something in [`CallFacts`] may have changed (`call:changed`): the page reads them again.
pub const CHANGED_EVENT: &str = "call:changed";

/// Where the window was left on each display, in the app's data folder. No name and no word of a call is in it.
const PLACES_FILE: &str = "call-window.json";
/// A window moved or sized by hand is kept once it stood still for this long.
const KEEP_AFTER: Duration = Duration::from_millis(500);

/// What a page asks for (`call_window`).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Does {
    /// It listens and has drawn.
    Ready,
    /// The answer to [`ASK_EVENT`].
    Alive,
    /// The X.
    Close,
    /// "Open again".
    Open,
    /// The square (Windows; a Mac's green button is the system's own).
    Enlarge,
    /// A narrow column beside the meeting, and back to the place and size from before.
    Side,
    Full,
    /// Above the meeting's own window, or only where the last click leaves it.
    OnTop,
    NotOnTop,
}

/// How the window stands (`call_facts`): what the system says, never what was last clicked.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CallFacts {
    /// The narrow column.
    pub side: bool,
    pub on_top: bool,
    /// The person shows the window and its small bar in screen shares.
    pub shown: bool,
    /// Only a press on that switch can show them from here on; the start of the next call can't.
    pub stays_private: bool,
    /// The line for both, that of the one of which more must be said; in the app's English words too.
    pub line: ShareLine,
    pub line_words: &'static str,
}

/// Whether the page of `label` may ask for this (pure): each window only what its own buttons do.
pub fn may(label: &str, does: Does) -> bool {
    match does {
        Does::Ready => WINDOWS.contains(&label),
        Does::Alive | Does::Close | Does::Enlarge | Does::Side | Does::Full | Does::OnTop | Does::NotOnTop => label == CALL,
        Does::Open => label == BAR,
    }
}

/// What becomes of the call window's own window.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Stand {
    /// It is there, and is built when it is not.
    Built,
    /// It stays when it is there, off the screen, and is not built: its page was given up, and loads again when the person
    /// opens the window.
    Kept,
    /// It goes.
    Gone,
}

/// Which of the two windows are built (pure), the second one the small bar: both while a call records, so either is there at
/// once; else only a window that shows. An idle app runs no page. `stays`: a closed window may stay, empty and unseen
/// ([`closed_stays`]). `kept`: so may one whose page was given up ([`GIVEN_UP_STAYS`]). `given_up`: its page was, or it could
/// not be built, while it was closed: then it waits for the person too, who does not look at it.
pub fn built_for(call: Call, stays: bool, kept: bool, given_up: bool) -> (Stand, bool) {
    let recording = call.recording != Recording::Off;
    let window = match call.shows {
        Shows::Window => Stand::Built,
        Shows::Bar(Why::Failed) if recording && kept => Stand::Kept,
        Shows::Bar(why) if recording && stays && why != Why::Failed => if given_up { Stand::Kept } else { Stand::Built },
        Shows::Bar(_) | Shows::Nothing => Stand::Gone,
    };
    (window, recording)
}

/// Whether the window stays when its page was given up. On Windows, where to build one may hold the whole app. On a Mac it
/// goes: the system loads a page that died by itself, over and over, for as long as its window is there.
const GIVEN_UP_STAYS: bool = cfg!(windows);

/// Whether a closed window may stay on the screen, empty: nobody sees it, and it is back at once. Not on Windows before
/// 2004, where a window left out of a screen share is a black box in it, an empty one too: there it goes, and is built
/// again when it is opened.
fn closed_stays() -> bool {
    #[cfg(windows)]
    {
        use crate::privacy::win::{Affinity, EXCLUDE_BUILD, System};
        System.build().is_some_and(|build| build >= EXCLUDE_BUILD)
    }
    #[cfg(not(windows))]
    true
}

/// What a window was last set to: wanted on the screen, its page drawn. None: not yet, or its page starts anew.
type LastSet = Option<(bool, bool)>;

struct Inner {
    /// The switch is on ([`FLAG`]); off, nothing that still comes in counts.
    on: bool,
    /// Nothing was heard of a recording yet since the switch went on ([`state::counts_as_first`]).
    fresh: bool,
    call: Call,
    /// The window comes in front as soon as it shows ([`state::comes_in_front`]).
    raise: bool,
    /// The window's page, watched while the window is built.
    watch: Option<Watch>,
    /// The page has drawn, for the window and for the bar.
    drawn: (bool, bool),
    /// What each window and the bar's words were last set to (wanted, drawn): done again only when something changed.
    /// Forgotten as a page says it is there, which knows nothing yet.
    set: (LastSet, LastSet),
    said: Option<state::BarNews>,
    /// The bar's page, watched while the bar is built.
    bar: Bar,
    /// The bar is to be on the screen, as last looked at ([`Call::bar_now`]).
    stood: bool,
    /// The page was lost in a window that stands, and none has drawn in it since, for the window and for the bar: on Windows
    /// it is off the screen meanwhile (`privacy::without_page`).
    lost: (bool, bool),
    /// The browser process under both ended, and neither was built since: its word comes from each of them.
    ended: bool,
    /// How many pages the window has had (the smoke test's count of loads).
    pages: u64,
    /// A load asked for here is under way: its start is no crash.
    loading: bool,
    places: Vec<FloatSpot>,
    /// The display the two are on ([`compact::display_key`]).
    display: Option<[i64; 4]>,
    /// Where it was last put from here: that is not a move of the person's.
    put: Option<Rect>,
    /// Its place before it was made as large as the screen.
    before: Option<Rect>,
    /// It is the narrow column, and its place before that.
    side: Option<Rect>,
    /// The page's zoom, as it was when the column was asked for ([`place::zoomed`]).
    zoom: f64,
    /// Kept above other windows; for as long as the app runs.
    on_top: bool,
    /// The person moved or sized it, last at this time; not kept yet.
    moved: Option<Instant>,
    /// Whether a running call's captions stand in this window, as last looked at ([`captions_stand`]). None: none are on.
    holds: Option<bool>,
    /// The window was given up, as last looked at ([`newly_given_up`]).
    failed: bool,
}

static INNER: Mutex<Inner> = Mutex::new(Inner {
    on: false,
    fresh: true,
    call: Call { recording: Recording::Off, shows: Shows::Nothing, signed_out: false },
    raise: false,
    watch: None,
    drawn: (false, false),
    set: (None, None),
    said: None,
    bar: Bar::unbuilt(),
    stood: false,
    lost: (false, false),
    ended: false,
    pages: 0,
    loading: false,
    places: Vec::new(),
    display: None,
    put: None,
    before: None,
    side: None,
    zoom: 1.0,
    on_top: true,
    moved: None,
    holds: None,
    failed: false,
});
/// Something was noted: the task looks at it at once.
static NEWS: Notify = Notify::const_new();

fn inner() -> MutexGuard<'static, Inner> {
    INNER.lock().unwrap_or_else(|p| p.into_inner())
}

/// Windows that waited may be built now (`page_life::wait_for_calm`).
pub fn may_build() {
    NEWS.notify_one();
}

/// Notes what happened; the task does the rest. With the switch off nothing counts, and going off is one step: nothing
/// comes in between the end of what shows and the end of listening.
fn note(event: Event) {
    let (changed, gone) = {
        let mut inner = inner();
        match event {
            Event::TurnedOff => inner.on = false,
            _ if !inner.on => return,
            _ => {}
        }
        let after = inner.call.after(event);
        let before = std::mem::replace(&mut inner.call, after);
        inner.raise = after.shows == Shows::Window && (inner.raise || state::comes_in_front(before, event, after));
        (before != after || inner.raise, after.recording == Recording::Off && after.shows == Shows::Nothing)
    };
    if gone {
        goal::goal_now().window_closed();
        crate::said_yes::gate::window_closed();
        crate::madad::after::forget();
    }
    if changed {
        NEWS.notify_one();
    }
}

/// What listens while the switch is on.
static LISTENS: Mutex<Option<[EventId; 2]>> = Mutex::new(None);
/// The one task runs, from the first time the switch is on.
static FOLLOWS: AtomicBool = AtomicBool::new(false);

/// Follows the switch ([`FLAG`]), at the app's start and whenever it changes (`ui_flags::announce`). On, it listens to the
/// recording from now on; off, both windows close at once and nothing listens. Its own smoke test
/// (`smoke::drive_call_window`) has it on.
pub fn follow_flag(app: &AppHandle, on: bool) {
    let on = on || crate::smoke::tests_call_window();
    let mut listens = LISTENS.lock().unwrap_or_else(|p| p.into_inner());
    if on == listens.is_some() {
        return;
    }
    if let Some(ids) = listens.take() {
        ids.into_iter().for_each(|id| app.unlisten(id));
        note(Event::TurnedOff);
        return;
    }
    let places = app.try_state::<crate::AppState>().map(|state| read_places(&state.data_dir)).unwrap_or_default();
    {
        let mut inner = inner();
        (inner.on, inner.fresh, inner.places) = (true, true, places);
    }
    let (starts, changed) = (app.clone(), app.clone());
    *listens = Some([
        app.listen_any("recording:state", move |event| {
            if hear(event.payload(), || wanted(&starts)) {
                crate::privacy::call_window_private_again(&starts);
                crate::madad::page_window::call_starts(&starts);
                if let (Some(state), Some(call)) = (starts.try_state::<crate::AppState>(), state::recording_id(event.payload())) {
                    goal::goal_now().starts(&crate::net::sync::paths::recordings(&state.data_dir), &call);
                }
            }
        }),
        app.listen_any("privacy:changed", move |_| tell_changed(&changed)),
    ]);
    if !FOLLOWS.swap(true, Ordering::SeqCst) {
        let app = app.clone();
        tauri::async_runtime::spawn(async move { follow(app).await });
    }
}

/// Whether the switch is on. With it off there is no call window, so its rules concern nobody.
pub fn switched_on() -> bool {
    inner().on
}

/// Whether the window or its small bar is wanted on the screen now, built or about to be built again.
pub fn stands() -> bool {
    inner().call.shows != Shows::Nothing
}

/// Whether the captions of a call stand in this window, so the captions window has nothing of its own to show. Not where the
/// page could not be drawn or the person does not want the window for this call and has not opened it, and not for a call from before the switch went on: this window leaves that one alone.
pub fn has_captions() -> bool {
    let inner = inner();
    draws_captions(inner.on, inner.fresh, inner.call.shows)
}

fn draws_captions(on: bool, fresh: bool, shows: Shows) -> bool {
    on && !fresh && !matches!(shows, Shows::Bar(state::Why::Failed | state::Why::NotWanted))
}

/// Where a call's captions stand now, looked at with everything else that changes here: this window may give up, close for
/// good or come back in the middle of a call, and the captions window then takes the lines over or gives them back.
///
/// On Windows a window that is given up says how busy the computer is, and the captions window may have to be built in that
/// moment. From then on it is calm first, and the building of every window has an end (`page_life::has_waited`).
fn place_captions(app: &AppHandle) {
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    let on = state.stream.captions_on() && state.capture.info().is_some_and(|i| i.mode == crate::audio::RecordingMode::Call);
    let (own, gave_up) = {
        let mut inner = inner();
        let shows = inner.call.shows;
        let gave_up = newly_given_up(&mut inner.failed, shows);
        let holds = draws_captions(inner.on, inner.fresh, shows);
        let (now, own) = captions_stand(inner.holds, on, holds);
        inner.holds = now;
        (own, gave_up)
    };
    if gave_up && cfg!(windows) {
        crate::page_life::wait_for_calm(app);
    }
    if let Some(own) = own {
        super::set_overlay_visible(app, super::OVERLAY, own);
    }
}

/// Whether the window was given up since it was last looked at, in whichever way (pure): said once for each time.
fn newly_given_up(was: &mut bool, shows: Shows) -> bool {
    let is = shows == Shows::Bar(state::Why::Failed);
    let was = std::mem::replace(was, is);
    is && !was
}

/// What is remembered of where the captions stand, and whether their own window comes (true) or goes (false) for it (pure).
/// Said once for each change; captions that are off move nothing.
fn captions_stand(before: Option<bool>, on: bool, holds: bool) -> (Option<bool>, Option<bool>) {
    let now = on.then_some(holds);
    (now, now.filter(|_| now != before).map(|holds| !holds))
}

/// Captions were turned on by hand. While the small bar stands for a closed window they would run unseen: it opens again.
/// One that could not be drawn stays closed, and the captions have their own window.
pub fn captions_asked_for() {
    let closed = inner().call.shows == Shows::Bar(state::Why::Closed);
    if closed {
        ask_for_it();
    }
}

/// The tray's "Show call window": it opens, or comes in front where the meeting covers it, and never takes the keyboard.
pub fn ask_for_it() {
    note(Event::Open);
}

/// A sign-in ends: what was typed for a call goes, with the page it was typed on. The window of a call that is recorded
/// stays as long as its recording does.
pub fn sign_in_ends() {
    // The window first: a page that is still there could write the words again.
    note(Event::SignInEnds);
    goal::goal_now().forget();
}

/// Whether the person wants the window for the call that starts now ("Open the call window" in Settings).
fn wanted(app: &AppHandle) -> bool {
    app.try_state::<crate::AppState>().is_none_or(|state| {
        let with_file = state.capture.info().is_some_and(|recording| recording.client_id.is_some());
        state.settings().call_window_opens.stays(with_file)
    })
}

/// What `recording:state` says. A call that ran before the switch went on is left alone until it ends. `wanted` is asked only
/// as a call starts. True when one starts with it.
fn hear(payload: &str, wanted: impl FnOnce() -> bool) -> bool {
    let Some(heard) = state::heard(payload) else { return false };
    let before = {
        let mut inner = inner();
        if inner.fresh && !state::counts_as_first(heard) {
            return false;
        }
        inner.fresh = false;
        inner.call.recording
    };
    // Asked outside the lock: it reads the settings and the recording.
    let quietly = before == Recording::Off && heard.0 != Recording::Off && !wanted();
    note(if quietly { Event::Quietly(heard.0) } else { Event::Recording(heard.0) });
    before == Recording::Off && inner().call.recording != Recording::Off
}

/// Whether a call is recorded now, also a paused one.
pub fn runs() -> bool {
    inner().call.recording != Recording::Off
}

fn tell_changed<R: Runtime>(app: &AppHandle<R>) {
    for label in WINDOWS {
        let _ = app.emit_to(label, CHANGED_EVENT, ());
    }
}

/// The one task: makes the screen what was noted, and looks at the pages while there is one to watch, and at the displays
/// while the small bar stands alone. With nothing built it waits for news and costs nothing.
async fn follow(app: AppHandle) {
    let mut screens_looked = Instant::now();
    loop {
        let again = {
            let inner = inner();
            if inner.watch.as_ref().is_some_and(Watch::is_watched) || inner.bar.waits() { Some(crash::ASK_EVERY) } else { inner.stood.then_some(super::SCREEN_CHECK) }
        };
        match again {
            Some(again) => {
                tokio::select! {
                    _ = NEWS.notified() => {}
                    _ = tokio::time::sleep(again) => {}
                }
            }
            None => NEWS.notified().await,
        }
        let look = screens_looked.elapsed() >= super::SCREEN_CHECK;
        if look {
            screens_looked = Instant::now();
        }
        let app = app.clone();
        // Builds and frame reads wait for the main thread: never on the runtime's own threads.
        let _ = tauri::async_runtime::spawn_blocking(move || {
            look_at_page(&app);
            carry_out(&app);
            // Nobody reads a call whose window is gone.
            if !stands() {
                crate::read_only::app::window_gone(&app);
            }
            place_captions(&app);
            keep_place(&app);
            if look {
                keep_on_a_display(&app);
                stand_bar(&app);
            }
        })
        .await;
    }
}

/// Makes the windows what [`Call`] says: built or gone, on the screen or not, the bar with its words.
fn carry_out<R: Runtime>(app: &AppHandle<R>) {
    let (call, news, ended, given_up) = {
        let mut inner = inner();
        let news = inner.call.bar_now(inner.drawn.0, inner.stood, inner.watch.as_ref().map_or(Duration::ZERO, Watch::away));
        inner.stood = news.is_some();
        (inner.call, news, inner.ended, inner.watch.as_ref().is_some_and(Watch::given_up))
    };
    let (window, bar) = built_for(call, closed_stays(), GIVEN_UP_STAYS, given_up);
    // The one that shows first: the bar comes before a window that nobody sees or that is away, and stands in for it.
    let first = [(CALL, window), (BAR, if bar { Stand::Built } else { Stand::Gone })];
    let order = if news.is_some() || ended { [first[1], first[0]] } else { first };
    for (label, wanted) in order {
        match (app.get_webview_window(label), wanted) {
            (None, Stand::Built) => {
                let waits = crate::page_life::builds_wait() || (label == BAR && !inner().bar.may_build(Instant::now()));
                if !waits && let Err(e) = build(app, label) {
                    eprintln!("[echoledger] the {} could not be opened: {e}", crate::privacy::window_name(label));
                    not_built(label);
                }
            }
            (Some(built), Stand::Gone) => take_down(&built),
            // Kept and not there: it went with the browser process, or could not be built. The person's press builds it.
            _ => {}
        }
    }
    {
        let mut inner = inner();
        if window == Stand::Gone {
            inner.watch = None;
        }
        if !bar {
            inner.bar = Bar::unbuilt();
        }
        if window == Stand::Gone && !bar {
            inner.display = None;
        }
    }
    #[cfg(windows)]
    off_without_page(app, call);
    let (window, bar, news) = {
        let mut inner = inner();
        let drawn = inner.drawn;
        let stands = news.is_some();
        let news = news.filter(|_| drawn.1);
        let changed = |was: &mut LastSet, now: (bool, bool)| (was.replace(now) != Some(now)).then_some(now);
        (
            changed(&mut inner.set.0, (call.shows == Shows::Window, drawn.0)),
            changed(&mut inner.set.1, (stands, drawn.1)),
            news.filter(|news| inner.said.replace(*news) != Some(*news)),
        )
    };
    // The bar's words before the bar.
    if let Some(news) = news {
        let _ = app.emit_to(BAR, BAR_EVENT, news);
    }
    for (label, now) in [(CALL, window), (BAR, bar)] {
        if let Some((wanted, drawn)) = now {
            if wanted && label == BAR {
                stand_bar(app);
            }
            show(app, label, wanted, drawn);
        }
    }
    // The wish stays until it is done: the first time the window comes on only once its capture flag reads back as set,
    // some looks after its page has drawn.
    let raise = {
        let inner = inner();
        inner.call.shows == Shows::Window && inner.drawn.0 && inner.raise
    };
    if raise && come_in_front(app) {
        inner().raise = false;
    }
}

/// A window could not be built, or not in time ([`limit`]). That counts as a page that was lost: tried again when the
/// computer is calm, and three times in a minute leave the small bar, which itself is tried for the whole call.
fn not_built(label: &str) {
    let now = Instant::now();
    {
        let mut inner = inner();
        if label == BAR {
            inner.bar.gone(now);
        } else if inner.watch.as_mut().is_some_and(|watch| watch.died(now, false) == Step::GiveUp) {
            inner.call = inner.call.after(Event::Failed);
        }
    }
}

/// Windows: a window whose page was lost is off the screen until a new one has drawn. Else the page of a mistake that
/// WebView2 puts there stands over the meeting, or what a page that hangs showed last. One that is closed stays off where a
/// closed window goes ([`closed_stays`]).
#[cfg(windows)]
fn off_without_page<R: Runtime>(app: &AppHandle<R>, call: Call) {
    let may_stand = call.shows == Shows::Window || closed_stays();
    let lost = {
        let mut inner = inner();
        if inner.drawn.0 && may_stand {
            inner.lost.0 = false;
        }
        if inner.drawn.1 {
            inner.lost.1 = false;
        }
        inner.lost
    };
    for (label, lost) in [(CALL, lost.0), (BAR, lost.1)] {
        crate::privacy::without_page(app, label, lost);
    }
}

/// Takes a window away, and forgets what was known of it.
fn take_down<R: Runtime>(built: &WebviewWindow<R>) {
    let call = built.label() == CALL;
    {
        let mut inner = inner();
        if call {
            (inner.drawn.0, inner.set.0, inner.lost.0) = (false, None, false);
            (inner.before, inner.side) = (None, None);
        } else {
            (inner.drawn.1, inner.set.1, inner.said, inner.lost.1) = (false, None, None, false);
        }
    }
    // A window that is gone has no keyboard to take.
    if call {
        keyboard_by_click(built, false);
    }
    let _ = built.destroy();
}

/// The window in front of the others, without the keyboard. Only one that is on the screen: it comes on for the first
/// time by the privacy service alone, once its capture flag reads back as set. False: it is not there yet.
fn come_in_front<R: Runtime>(app: &AppHandle<R>) -> bool {
    let Some(window) = app.get_webview_window(CALL).filter(|window| window.is_visible().unwrap_or(false)) else { return false };
    super::bring_to_front(app, &window);
    #[cfg(windows)]
    {
        use windows::Win32::Foundation::HWND;
        use windows::Win32::UI::WindowsAndMessaging::{HWND_NOTOPMOST, SWP_NOACTIVATE, SWP_NOMOVE, SWP_NOSIZE, SetWindowPos};
        // The lock is let go before the handle is asked for: that waits for the main thread.
        let on_top = inner().on_top;
        if !on_top && let Ok(own) = window.hwnd() {
            let own = own.0 as isize;
            let _ = window.run_on_main_thread(move || {
                // Back among the ordinary windows, in front of them: Windows lets no app in the background do that in one
                // step.
                // SAFETY: the window's own handle, on the thread that owns it.
                let _ = unsafe { SetWindowPos(HWND(own as *mut _), Some(HWND_NOTOPMOST), 0, 0, 0, 0, SWP_NOMOVE | SWP_NOSIZE | SWP_NOACTIVATE) };
            });
        }
    }
    true
}

/// Puts a built window on the screen or takes it off: its page is told, clicks go to it or through it, a press in the
/// window gives it the keyboard or it gives that back, and a Mac's is solid or see-through. One whose page has not
/// drawn yet stays unseen; [`Does::Ready`] brings the task back here.
fn show<R: Runtime>(app: &AppHandle<R>, label: &str, wanted: bool, drawn: bool) {
    let Some(window) = app.get_webview_window(label) else { return };
    let seen = wanted && drawn;
    let _ = super::styles::click_through(&window, !seen);
    if label == CALL {
        keyboard_by_click(&window, seen);
    }
    if drawn {
        let _ = app.emit_to(label, SHOW_EVENT, wanted);
    }
    #[cfg(target_os = "macos")]
    if seen { super::macos::show_drawn(&window, false) } else { super::macos::see_through(&window) }
}

/// Whether a press in the window gives it the keyboard. Opening it, or anything it draws, never does. Taken off the
/// screen it gives the keyboard back to the app that had it.
#[cfg(target_os = "macos")]
fn keyboard_by_click<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    super::macos::keyboard_by_click(window, on);
}

#[cfg(windows)]
fn keyboard_by_click<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        use windows::Win32::Foundation::HWND;
        use windows::Win32::UI::WindowsAndMessaging::{GetForegroundWindow, IsWindow, SetForegroundWindow};
        // Focusable: `WS_EX_NOACTIVATE` goes, and a press makes it the window in front.
        let _ = super::styles::keyboard_by_press(&target, on);
        let Ok(own) = target.hwnd() else { return };
        let before = BEFORE.load(std::sync::atomic::Ordering::SeqCst);
        // SAFETY: each takes any handle or none and only reads, or brings another window to the front, which the system
        // allows the process in front; a window that is gone is never brought back.
        unsafe {
            if !on && GetForegroundWindow().0 == own.0 && before != 0 && IsWindow(Some(HWND(before as *mut _))).as_bool() {
                let _ = SetForegroundWindow(HWND(before as *mut _));
            }
        }
    });
}

#[cfg(not(any(target_os = "macos", windows)))]
fn keyboard_by_click<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    let _ = super::styles::keyboard_by_press(window, on);
}

/// Windows: the last window in front that is not the call window (its handle; 0: none), looked at while a call runs.
#[cfg(windows)]
static BEFORE: std::sync::atomic::AtomicIsize = std::sync::atomic::AtomicIsize::new(0);

#[cfg(windows)]
fn note_front<R: Runtime>(window: &WebviewWindow<R>) {
    let Ok(own) = window.hwnd() else { return };
    // SAFETY: it takes nothing and answers a handle, null for none.
    let front = unsafe { windows::Win32::UI::WindowsAndMessaging::GetForegroundWindow() };
    if !front.0.is_null() && front.0 != own.0 {
        BEFORE.store(front.0 as isize, std::sync::atomic::Ordering::SeqCst);
    }
}

/// The building of one of the two begins now. Noted before it: its page may say that it has drawn while the build still runs.
fn begins(label: &str) {
    let (mut inner, now) = (inner(), Instant::now());
    inner.ended = false;
    if label == CALL {
        match inner.watch.as_mut() {
            Some(watch) => watch.built_again(now),
            None => inner.watch = Some(Watch::new(now)),
        }
        inner.drawn.0 = false;
        inner.loading = true;
    } else {
        inner.bar.built(now);
    }
}

/// Builds one of the two, hidden, at its place. It is never focused and never takes the keyboard by itself. On Windows it may
/// not be begun, because another window had no answer just before: then nothing is noted, nothing has failed, and
/// [`may_build`] has it asked for again when the computer is calm.
fn build<R: Runtime>(app: &AppHandle<R>, label: &str) -> tauri::Result<()> {
    #[cfg(target_os = "macos")]
    let window = {
        begins(label);
        let (app, label) = (app.clone(), label.to_string());
        let (on_main, on_top) = (app.clone(), inner().on_top);
        super::macos::build_on_main_as_panel(&on_main, move || {
            let window = build_window(&app, &label)?;
            super::macos::unseen_until_drawn(&window);
            super::macos::note_built(&window);
            mac::frame(&window, on_top);
            if label == CALL {
                mac::colour_strip(&window);
            }
            Ok(window)
        })
        .unwrap_or(Err(tauri::Error::FailedToReceiveMessage))?
    };
    // On the main thread itself: only there it can be told to end.
    #[cfg(windows)]
    let window = {
        let label = label.to_string();
        let built = limit::on_main(app, move |app| {
            begins(&label);
            build_window(app, &label)
        });
        let Some(built) = built else { return Ok(()) };
        built?
    };
    #[cfg(not(any(target_os = "macos", windows)))]
    let window = {
        begins(label);
        build_window(app, label)?
    };
    let _ = super::styles::click_through(&window, true);
    #[cfg(windows)]
    watch_process(&window);
    if let Some(desk) = super::Desk::read(&window) {
        // On the display it was used on last; the first time the primary one, where the main window and the pill open.
        let at = place::last_used(&inner().places, &desk.rects());
        let (area, scale) = at.map_or_else(|| desk.primary(), |at| desk.areas[at]);
        put_on(&window, area, scale, None);
    }
    Ok(())
}

fn build_window<R: Runtime>(app: &AppHandle<R>, label: &str) -> tauri::Result<WebviewWindow<R>> {
    let call = label == CALL;
    let size = if call { place::LEAST } else { place::BAR };
    let on_top = !call || inner().on_top;
    let builder = crate::smoke::stands::hears(crate::smoke::isolate(WebviewWindowBuilder::new(app, label, WebviewUrl::App("index.html".into()))))
        .title("EchoLedger")
        .inner_size(size.width, size.height)
        .resizable(call)
        .min_inner_size(size.width, size.height)
        .always_on_top(on_top)
        .skip_taskbar(true)
        .visible_on_all_workspaces(true)
        .focused(false)
        .focusable(false)
        .accept_first_mouse(true)
        // Built off the screen: the privacy service brings it on once its capture flag reads back as set.
        .visible(false)
        .on_page_load(|window, load| {
            if window.label() == CALL && load.event() == PageLoadEvent::Started {
                page_starts();
            }
        });
    // A Mac's window has the system's own title strip with its three buttons; everywhere else the page draws its frame.
    #[cfg(target_os = "macos")]
    let builder = if call { mac::with_strip(builder) } else { builder.decorations(false).shadow(false).transparent(true) };
    #[cfg(not(target_os = "macos"))]
    let builder = builder.decorations(false).shadow(false).transparent(true).no_redirection_bitmap(true);
    crate::privacy::window(app, builder, label, crate::privacy::kind_for(label), |b| b)
}

/// The window's page starts to load. Asked for here, that is the load under way; else the system loads a page whose
/// process died (a Mac does so by itself).
fn page_starts() {
    let mut inner = inner();
    inner.drawn.0 = false;
    if std::mem::take(&mut inner.loading) {
        return;
    }
    inner.lost.0 = true;
    let step = inner.watch.as_mut().map_or(Step::Wait, |watch| watch.died(Instant::now(), true));
    if step == Step::GiveUp {
        inner.call = inner.call.after(Event::Failed);
    }
    drop(inner);
    NEWS.notify_one();
}

/// Windows: one of WebView2's processes failed. Only what takes the page away counts ([`crash::fault`]).
#[cfg(windows)]
fn watch_process<R: Runtime>(window: &WebviewWindow<R>) {
    let call = window.label() == CALL;
    let _ = window.with_webview(move |webview| {
        use webview2_com::ProcessFailedEventHandler;
        // SAFETY: WebView2's COM calls on the controller this window owns, made on the thread Tauri runs this on.
        unsafe {
            let Ok(core) = webview.controller().CoreWebView2() else { return };
            let mut token = 0i64;
            let _ = core.add_ProcessFailed(
                &ProcessFailedEventHandler::create(Box::new(move |_, failed| {
                    let mut kind = webview2_com::Microsoft::Web::WebView2::Win32::COREWEBVIEW2_PROCESS_FAILED_KIND::default();
                    if let Some(failed) = failed
                        && failed.ProcessFailedKind(&mut kind).is_ok()
                        && let Some(fault) = crash::fault(kind.0)
                    {
                        let mut faults = FAULTS.lock().unwrap_or_else(|p| p.into_inner());
                        let known = if call { &mut faults.0 } else { &mut faults.1 };
                        *known = (*known).max(Some(fault));
                        drop(faults);
                        NEWS.notify_one();
                    }
                    Ok(())
                })),
                &mut token,
            );
        }
    });
}

/// The gravest fault WebView2 told of since the task last looked, by the window and by the bar.
#[cfg(windows)]
static FAULTS: Mutex<(Option<crash::Fault>, Option<crash::Fault>)> = Mutex::new((None, None));

fn process_failed() -> (Option<Fault>, Option<Fault>) {
    #[cfg(windows)]
    return std::mem::take(&mut *FAULTS.lock().unwrap_or_else(|p| p.into_inner()));
    #[cfg(not(windows))]
    (None, None)
}

/// One look at the small bar's page. Gone, it counts as not drawn, before it is an empty strip that takes clicks, and it is
/// loaded again in its window.
fn look_at_bar<R: Runtime>(app: &AppHandle<R>, failed: Option<Fault>) {
    let Some(bar) = app.get_webview_window(BAR) else { return };
    let load = {
        let mut inner = inner();
        let now = Instant::now();
        let gone = failed == Some(Fault::PageGone);
        if gone {
            inner.bar.gone(now);
        }
        let load = inner.bar.tick(now);
        if gone || load {
            (inner.drawn.1, inner.lost.1) = (false, true);
        }
        load
    };
    if load {
        eprintln!("[echoledger] the small bar's page is gone or did not draw: it loads again, the recording goes on");
        let _ = bar.reload();
    }
}

/// WebView2's browser process ended (Windows), and with it the page of both windows: both go, and are built again when the
/// computer is calm. False when that is known already: the word comes from each of the two.
fn browser_ended<R: Runtime>(app: &AppHandle<R>) -> bool {
    {
        let mut inner = inner();
        if std::mem::replace(&mut inner.ended, true) {
            return false;
        }
        inner.bar.gone(Instant::now());
    }
    eprintln!("[echoledger] the web view's browser process ended: the call window and the small bar are built anew, the recording goes on");
    crate::page_life::wait_for_calm(app);
    WINDOWS.iter().filter_map(|label| app.get_webview_window(label)).for_each(|window| take_down(&window));
    true
}

/// One look at the pages: the window's is asked whether it is alive, loaded again when it is not or when the person opens a
/// window whose page was given up, and given up when that keeps happening.
fn look_at_page<R: Runtime>(app: &AppHandle<R>) {
    let (failed, bar_failed) = process_failed();
    let ended = crash::browser_ended(failed, bar_failed);
    // Its word a second time says nothing new of the window either.
    let failed = if ended { browser_ended(app).then_some(Fault::AllGone) } else { failed };
    if !ended {
        look_at_bar(app, bar_failed);
    }
    let step = {
        let mut inner = inner();
        let (seen, now) = (inner.call.shows == Shows::Window, Instant::now());
        if matches!(failed, Some(Fault::PageGone | Fault::AllGone)) {
            inner.drawn.0 = false;
            inner.lost.0 = failed == Some(Fault::PageGone);
        }
        let drawn = inner.drawn.0;
        let step = match inner.watch.as_mut() {
            None => return,
            Some(watch) if seen && watch.given_up() => watch.opened(now, drawn),
            Some(watch) => match failed {
                Some(fault) => watch.told(now, fault),
                None => watch.tick(now, seen),
            },
        };
        if matches!(step, Step::Load | Step::GiveUp) {
            (inner.drawn.0, inner.lost.0) = (false, !ended);
        }
        match step {
            Step::Load => inner.loading = true,
            Step::GiveUp => inner.call = inner.call.after(Event::Failed),
            Step::Wait | Step::Ask | Step::Build => {}
        }
        step
    };
    // No window that could load it: it went with the browser process, or could not be built. So it is built, when it is calm.
    let Some(window) = app.get_webview_window(CALL) else {
        if cfg!(windows) && matches!(step, Step::Load | Step::Build) {
            crate::page_life::wait_for_calm(app);
        }
        return;
    };
    #[cfg(windows)]
    note_front(&window);
    match step {
        Step::Ask => {
            let _ = app.emit_to(CALL, ASK_EVENT, ());
        }
        Step::Load => {
            eprintln!("[echoledger] the call window's page is gone or does not answer: loaded again, the recording goes on");
            let _ = window.reload();
        }
        // The browser process ended: seen to above.
        Step::Build if ended => {}
        Step::Build => {
            eprintln!("[echoledger] the call window's page does not come back by loading it: its window is built anew, the recording goes on");
            if cfg!(windows) {
                crate::page_life::wait_for_calm(app);
            }
            take_down(&window);
        }
        Step::GiveUp => eprintln!("[echoledger] the call window's page failed {} times in a minute, or did not draw in one: the small bar stays, the recording goes on", crash::FAILURES),
        Step::Wait => {}
    }
}

/// The page of one of the two asks for something. Another window, or something it has no button for, is refused. `zoom`,
/// in percent, goes with the side view: larger text needs a wider column.
#[tauri::command]
pub async fn call_window<R: Runtime>(window: WebviewWindow<R>, does: Does, zoom: Option<u16>) -> crate::error::AppResult<()> {
    if !may(window.label(), does) {
        return Err(crate::error::AppError::msg("Only the call window can do that."));
    }
    match does {
        Does::Ready => {
            {
                let mut inner = inner();
                if window.label() == CALL {
                    (inner.drawn.0, inner.set.0) = (true, None);
                    inner.loading = false;
                    inner.pages += 1;
                    if let Some(watch) = inner.watch.as_mut() {
                        watch.drawn();
                    }
                } else {
                    (inner.drawn.1, inner.set.1, inner.said) = (true, None, None);
                    inner.bar.drawn(Instant::now());
                }
            }
            NEWS.notify_one();
        }
        Does::Alive => {
            if let Some(watch) = inner().watch.as_mut() {
                watch.answered();
            }
        }
        Does::Close => note(Event::Close),
        Does::Open => note(Event::Open),
        Does::Enlarge => {
            let _ = tauri::async_runtime::spawn_blocking(move || {
                enlarge(&window);
                tell_changed(window.app_handle());
            })
            .await;
        }
        Does::Side | Does::Full => {
            let _ = tauri::async_runtime::spawn_blocking(move || {
                to_side(&window, does == Does::Side, place::zoomed(zoom));
                tell_changed(window.app_handle());
            })
            .await;
        }
        Does::OnTop | Does::NotOnTop => {
            let on_top = does == Does::OnTop;
            inner().on_top = on_top;
            keep_on_top(&window, on_top)?;
            tell_changed(window.app_handle());
        }
    }
    Ok(())
}

/// How the window stands now ([`CallFacts`]).
#[tauri::command]
pub async fn call_facts(window: WebviewWindow) -> crate::error::AppResult<CallFacts> {
    if !WINDOWS.contains(&window.label()) {
        return Err(crate::error::AppError::msg("Only the call window can do that."));
    }
    let app = window.app_handle().clone();
    let (shown, line) = crate::privacy::call_window_share(&app).await;
    let stays_private = crate::privacy::call_window_stays_private(&app);
    let (side, on_top) = tauri::async_runtime::spawn_blocking(move || {
        let call = app.get_webview_window(CALL);
        (call.as_ref().is_some_and(is_side), call.as_ref().is_some_and(is_on_top))
    })
    .await
    .unwrap_or_default();
    Ok(CallFacts { side, on_top, shown, stays_private, line, line_words: line.words() })
}

/// Shows the call window and its small bar in screen shares, or leaves them out; the facts after it. Their own switch, as
/// the answer card has one: "Show captions in screen shares" never shows them, because what they say of prices and offers
/// is for the person alone.
#[tauri::command]
pub async fn call_share(window: WebviewWindow, shown: bool) -> crate::error::AppResult<CallFacts> {
    if window.label() != CALL {
        return Err(crate::error::AppError::msg("Only the call window can do that."));
    }
    crate::privacy::set_shown_in_shares(window.app_handle(), Pinned::Call, shown)?;
    tell_changed(window.app_handle());
    call_facts(window).await
}

/// The recording of the call a page names (none on the page before a call), and the call that is recorded now.
fn goal_of(window: &WebviewWindow, call: Option<&str>) -> crate::error::AppResult<(Option<String>, Option<String>)> {
    if window.label() != CALL {
        return Err(crate::error::AppError::msg("Only the call window can do that."));
    }
    let runs = crate::madad::hear::recorded_now(window.app_handle());
    let of = call.map(|call| crate::madad::hear::recording_of(call).ok_or_else(|| crate::error::AppError::msg("This call is over.")));
    Ok((of.transpose()?, runs))
}

/// "What do you want from this call?" ([`goal`]): what the person typed for `call`, or for the next one; empty when nothing.
#[tauri::command]
pub async fn call_goal(window: WebviewWindow, call: Option<String>) -> crate::error::AppResult<String> {
    let (of, runs) = goal_of(&window, call.as_deref())?;
    Ok(goal::goal_now().text(goal::Of { call: of.as_deref(), runs: runs.as_deref() }).to_owned())
}

/// Keeps it, at most [`goal::MOST`] letters; empty takes it back.
#[tauri::command]
pub async fn call_goal_set(window: WebviewWindow, call: Option<String>, text: String) -> crate::error::AppResult<()> {
    let (of, runs) = goal_of(&window, call.as_deref())?;
    let recordings = crate::net::sync::paths::recordings(&window.state::<crate::AppState>().data_dir);
    let kept = goal::goal_now().set(&recordings, goal::Of { call: of.as_deref(), runs: runs.as_deref() }, &text);
    kept.then_some(()).ok_or_else(|| crate::error::AppError::msg("This call is over."))
}

/// Above ordinary windows, or only where the last click leaves it.
pub fn keep_on_top<R: Runtime>(window: &WebviewWindow<R>, on_top: bool) -> tauri::Result<()> {
    #[cfg(target_os = "macos")]
    {
        mac::keep_on_top(window, on_top);
        Ok(())
    }
    // Not the window library's: it would hide the window with it (`styles`).
    #[cfg(windows)]
    {
        use windows::Win32::UI::WindowsAndMessaging::{HWND_NOTOPMOST, HWND_TOPMOST, SWP_NOACTIVATE, SWP_NOMOVE, SWP_NOSIZE, SetWindowPos};
        let target = window.clone();
        window.run_on_main_thread(move || {
            let Ok(own) = target.hwnd() else { return };
            // SAFETY: the window's own handle, on the thread that owns it; it neither moves, sizes nor activates it.
            let _ = unsafe { SetWindowPos(own, Some(if on_top { HWND_TOPMOST } else { HWND_NOTOPMOST }), 0, 0, 0, 0, SWP_NOMOVE | SWP_NOSIZE | SWP_NOACTIVATE) };
        })
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    window.set_always_on_top(on_top)
}

/// Whether the system keeps the window above ordinary ones.
fn is_on_top<R: Runtime>(window: &WebviewWindow<R>) -> bool {
    #[cfg(windows)]
    {
        use windows::Win32::UI::WindowsAndMessaging::{GWL_EXSTYLE, GetWindowLongPtrW, WS_EX_TOPMOST};
        // SAFETY: it takes any handle and only reads.
        window.hwnd().is_ok_and(|own| unsafe { GetWindowLongPtrW(own, GWL_EXSTYLE) } & WS_EX_TOPMOST.0 as isize != 0)
    }
    #[cfg(target_os = "macos")]
    return mac::is_on_top(window);
    #[cfg(not(any(target_os = "macos", windows)))]
    window.is_always_on_top().unwrap_or(false)
}

/// How things stand, for the smoke test: what shows, whether each page has drawn, and how many pages the window has had.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Standing {
    pub shows: Shows,
    pub drawn: (bool, bool),
    pub pages: u64,
}

pub fn standing() -> Standing {
    let inner = inner();
    Standing { shows: inner.call.shows, drawn: inner.drawn, pages: inner.pages }
}

/// How the call window stands, for a test from outside (`smoke::stands`): what is shown, where, on which display, whether it
/// is left out of screen shares, and whether one of the two windows has the keyboard. In physical pixels.
pub fn how_it_stands<R: Runtime>(app: &AppHandle<R>) -> serde_json::Value {
    let Standing { shows, drawn, pages } = standing();
    let shows = match shows {
        Shows::Window => "window",
        Shows::Bar(_) => "bar",
        Shows::Nothing => "nothing",
    };
    // Read before the windows are asked: they answer on the main thread, which may wait for the same lock.
    let stood = inner().stood;
    let window = app.get_webview_window(CALL);
    let of = |read: fn(&WebviewWindow<R>) -> Option<serde_json::Value>| window.as_ref().and_then(read);
    serde_json::json!({
        "shows": shows,
        "drawn": drawn.0,
        // The small bar is there for the person, also in the place of a window that is away.
        "bar": stood && drawn.1 && app.get_webview_window(BAR).is_some_and(|bar| bar.is_visible().unwrap_or(false)),
        "pages": pages,
        "visible": of(|w| w.is_visible().ok().map(Into::into)),
        "place": of(|w| w.outer_position().ok().map(|at| serde_json::json!([at.x, at.y]))),
        "size": of(|w| w.outer_size().ok().map(|size| serde_json::json!([size.width, size.height]))),
        "scale": of(|w| w.scale_factor().ok().map(Into::into)),
        "display": of(|w| w.current_monitor().ok().flatten().map(|on| {
            let (at, size) = (on.position(), on.size());
            serde_json::json!([at.x, at.y, size.width, size.height])
        })),
        "left_out": crate::privacy::read_flag(app, CALL).map(|read| format!("{read:?}")),
        "keyboard": has_keyboard(app),
        "concealed": app.try_state::<crate::privacy::Privacy>().map(|privacy| privacy.concealed()),
    })
}

/// The X and "Open again" pressed by the smoke test.
pub fn press(open: bool) {
    note(if open { Event::Open } else { Event::Close });
}

/// Whether one of the two windows has the keyboard now (the smoke test only).
pub fn has_keyboard<R: Runtime>(app: &AppHandle<R>) -> bool {
    WINDOWS.iter().any(|label| app.get_webview_window(label).is_some_and(|window| window.is_focused().unwrap_or(false)))
}

/// A press in the window's page, handed to it as AppKit does (the smoke test only).
#[cfg(target_os = "macos")]
pub fn press_in_page<R: Runtime>(app: &AppHandle<R>) {
    if let Some(window) = app.get_webview_window(CALL) {
        mac::press(&window);
    }
}

/// The side view and back, the square from the side view and back, and "Keep on top" off and on, each read back from the
/// system (the smoke test only): what is wrong, if anything.
pub fn side_and_top_hold<R: Runtime>(app: &AppHandle<R>) -> Result<(), String> {
    let window = app.get_webview_window(CALL).ok_or("the call window is not there")?;
    let within = |what: &str, done: &dyn Fn() -> bool| {
        let from = Instant::now();
        while !done() {
            if from.elapsed() > Duration::from_secs(2) {
                return Err(format!("{what} did not happen ({:?})", super::frame_of(&window)));
            }
            std::thread::sleep(Duration::from_millis(20));
        }
        Ok(())
    };
    let before = super::frame_of(&window).ok_or("the call window has no frame")?;
    to_side(&window, true, 1.0);
    within("the side view", &|| is_side(&window))?;
    to_side(&window, false, 1.0);
    within("the way back from the side view", &|| super::frame_of(&window) == Some(before))?;
    to_side(&window, true, 1.0);
    within("the side view again", &|| is_side(&window))?;
    enlarge(&window);
    within("the square in the side view", &|| !is_side(&window) && super::frame_of(&window).is_some_and(|(_, size)| size.0 > before.1.0))?;
    enlarge(&window);
    within("the way back from the square", &|| super::frame_of(&window) == Some(before))?;
    for on_top in [false, true] {
        inner().on_top = on_top;
        keep_on_top(&window, on_top).map_err(|e| e.to_string())?;
        within(if on_top { "keeping it on top" } else { "letting it go under other windows" }, &|| is_on_top(&window) == on_top)?;
        // Asked for behind the meeting it comes in front, and stays an ordinary window where it is one.
        come_in_front(app);
        within("coming in front", &|| is_on_top(&window) == on_top)?;
        if has_keyboard(app) {
            return Err("the call window took the keyboard as it came in front".into());
        }
    }
    Ok(())
}

/// The process that draws the window's page (the smoke test only).
#[cfg(target_os = "macos")]
pub fn page_process<R: Runtime>(app: &AppHandle<R>) -> Option<i32> {
    mac::page_process(&app.get_webview_window(CALL)?)
}

/// Kills the process that draws the window's page, as a crash would (the smoke test only). False when it cannot.
pub fn kill_page<R: Runtime>(app: &AppHandle<R>) -> bool {
    let Some(window) = app.get_webview_window(CALL) else { return false };
    #[cfg(target_os = "macos")]
    return mac::kill_page(&window);
    #[cfg(windows)]
    return window
        .with_webview(|webview| {
            // SAFETY: WebView2's COM calls on the controller this window owns, made on the thread Tauri runs this on.
            unsafe {
                let Ok(core) = webview.controller().CoreWebView2() else { return };
                let done = webview2_com::CallDevToolsProtocolMethodCompletedHandler::create(Box::new(|_, _| Ok(())));
                let _ = core.CallDevToolsProtocolMethod(windows::core::w!("Page.crash"), windows::core::w!("{}"), &done);
            }
        })
        .is_ok();
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        let _ = window;
        false
    }
}

/// What a window event of the two means: a Mac's red and yellow buttons and Alt+F4 are the X (nothing is ever really
/// closed), a move or a new size is the person's, and a window that is gone is not watched any more.
pub fn window_event(window: &tauri::Window, event: &WindowEvent) {
    if !WINDOWS.contains(&window.label()) {
        return;
    }
    match event {
        WindowEvent::CloseRequested { api, .. } => {
            api.prevent_close();
            if window.label() == CALL {
                note(Event::Close);
            }
        }
        #[cfg(target_os = "macos")]
        WindowEvent::ThemeChanged(_) if window.label() == CALL => {
            if let Some(call) = window.app_handle().get_webview_window(CALL) {
                mac::colour_strip(&call);
            }
        }
        WindowEvent::Moved(_) | WindowEvent::Resized(_) if window.label() == CALL => {
            inner().moved = Some(Instant::now());
        }
        _ => {}
    }
}

// ---- Its place ------------------------------------------------------------------------------------------------------

/// Screen units in one CSS px: 1 on a Mac (points), the display's scale on Windows.
fn unit_for(scale: f64) -> f64 {
    if cfg!(target_os = "macos") { 1.0 } else { scale }
}

/// A body on a display ([`compact::local_work`]'s px) as a window's top-left in screen units and its size in CSS px.
fn frame_on(body: Rect, area: WorkArea, unit: f64) -> ((i32, i32), (f64, f64)) {
    let at = |start: i32, v: f64| start + (v * unit).round() as i32;
    ((at(area.x, body.x), at(area.y, body.y)), (body.width, body.height))
}

/// [`frame_on`] the other way round.
fn body_on(at: (i32, i32), size: (u32, u32), area: WorkArea, unit: f64) -> Rect {
    let own = |v: i32| (f64::from(v) / unit).round();
    Rect { x: own(at.0 - area.x), y: own(at.1 - area.y), width: own(size.0 as i32), height: own(size.1 as i32) }
}

/// Puts a window on a display: the bar in its place, the window at `body` or where it was left there.
fn put_on<R: Runtime>(window: &WebviewWindow<R>, area: WorkArea, scale: f64, body: Option<Rect>) {
    let unit = unit_for(scale);
    let work = compact::local_work(area, unit);
    let body = if window.label() == BAR {
        place::bar(work, captions_there(window.app_handle(), area, unit))
    } else {
        let mut inner = inner();
        let display = compact::display_key(area);
        let body = match body {
            None => place::opens(&inner.places, display, work),
            Some(body) if inner.side.is_some() => place::beside(body, work, inner.zoom),
            Some(body) => place::inside(body, work),
        };
        inner.put = Some(body);
        body
    };
    inner().display = Some(compact::display_key(area));
    // Its smallest size first, or the system would keep a column at the large window's, and on a low display push the
    // bottom of either off the screen.
    if window.label() == CALL {
        allow(window, work);
    }
    let (at, size) = frame_on(body, area, unit);
    super::set_frame(window, at, place::page_of(size, edges_of(window)), Some(scale));
}

/// Where the captions stand on this display now; none when they are not on the screen, or on another one.
fn captions_there<R: Runtime>(app: &AppHandle<R>, area: WorkArea, unit: f64) -> Option<Rect> {
    let captions = app.get_webview_window(super::OVERLAY).filter(|captions| captions.is_visible().unwrap_or(false))?;
    let (at, size) = super::frame_of(&captions)?;
    super::geometry::contains(area, super::centre(at, size)).then(|| body_on(at, size, area, unit))
}

/// The small bar at its place as the captions stand now: as it comes on, and while it stands there. Moved only when that
/// is another place.
fn stand_bar<R: Runtime>(app: &AppHandle<R>) {
    let (display, stands) = {
        let inner = inner();
        (inner.display, inner.stood)
    };
    let Some(bar) = app.get_webview_window(BAR).filter(|_| stands) else { return };
    let (Some(desk), Some((at, size))) = (super::Desk::read(&bar), super::frame_of(&bar)) else { return };
    let Some(&(area, scale)) = desk.areas.iter().find(|(area, _)| Some(compact::display_key(*area)) == display) else { return };
    let unit = unit_for(scale);
    let wanted = place::bar(compact::local_work(area, unit), captions_there(app, area, unit));
    if !place::same(body_on(at, size, area, unit), wanted) {
        put_on(&bar, area, scale, None);
    }
}

/// What the system draws around the page, in CSS px: a Mac's title strip. A body is all of a window, a size set is the
/// page's alone.
fn edges_of<R: Runtime>(window: &WebviewWindow<R>) -> (f64, f64) {
    let scale = window.scale_factor().unwrap_or(1.0);
    match (window.outer_size(), window.inner_size()) {
        (Ok(all), Ok(page)) => (f64::from(all.width.saturating_sub(page.width)) / scale, f64::from(all.height.saturating_sub(page.height)) / scale),
        _ => (0.0, 0.0),
    }
}

/// The square: as large as the screen allows, and back. In the side view too, which it ends, as a Mac's green button does.
fn enlarge<R: Runtime>(window: &WebviewWindow<R>) {
    let (Some(desk), Some((at, size))) = (super::Desk::read(window), super::frame_of(window)) else { return };
    let (area, scale) = desk.holding(super::centre(at, size));
    let unit = unit_for(scale);
    let work = compact::local_work(area, unit);
    let body = {
        let mut inner = inner();
        let (body, before) = match inner.side.take() {
            Some(was) => place::enlarged_from_side(was, inner.before, work),
            None => place::enlarged(body_on(at, size, area, unit), inner.before, work),
        };
        inner.before = before;
        body
    };
    put_on(window, area, scale, Some(body));
}

/// The window as a narrow column at the nearer edge, or back at its place and size from before. Asked for again with
/// another zoom, the column takes the width for that.
fn to_side<R: Runtime>(window: &WebviewWindow<R>, side: bool, zoom: f64) {
    let (Some(desk), Some((at, size))) = (super::Desk::read(window), super::frame_of(window)) else { return };
    let (area, scale) = desk.holding(super::centre(at, size));
    let now = body_on(at, size, area, unit_for(scale));
    let body = {
        let mut inner = inner();
        match (side, inner.side) {
            (true, None) => {
                (inner.side, inner.zoom) = (Some(now), zoom);
                now
            }
            (true, Some(_)) if inner.zoom != zoom => {
                inner.zoom = zoom;
                now
            }
            (false, Some(before)) => {
                inner.side = None;
                before
            }
            _ => return,
        }
    };
    put_on(window, area, scale, Some(body));
}

/// The smallest size the person can give it on the display it is on ([`place::least`]).
fn allow<R: Runtime>(window: &WebviewWindow<R>, work: Rect) {
    let least = place::least(inner().side.is_some(), work);
    let (width, height) = place::page_of((least.width, least.height), edges_of(window));
    let _ = window.set_min_size(Some(tauri::LogicalSize::new(width, height)));
}

/// Whether it is the narrow column now: asked for, and not made wide again by hand.
fn is_side<R: Runtime>(window: &WebviewWindow<R>) -> bool {
    // The lock is let go before the frame is read: that waits for the main thread.
    let limit = {
        let inner = inner();
        inner.side.map(|_| place::SIDE_BELOW * inner.zoom)
    };
    let unit = unit_for(window.scale_factor().unwrap_or(1.0));
    limit.is_some_and(|limit| super::frame_of(window).is_some_and(|(_, size)| f64::from(size.0) / unit < limit))
}

/// Keeps the place the person gave the window, once it stands still.
fn keep_place<R: Runtime>(app: &AppHandle<R>) {
    let still = inner().moved.is_some_and(|at| at.elapsed() >= KEEP_AFTER);
    if !still {
        return;
    }
    let Some(window) = app.get_webview_window(CALL) else { return };
    let (Some(desk), Some((at, size))) = (super::Desk::read(&window), super::frame_of(&window)) else { return };
    let (area, scale) = desk.holding(super::centre(at, size));
    let body = body_on(at, size, area, unit_for(scale));
    let column = is_side(&window);
    if !column && inner().side.take().is_some() {
        // Made wide again by hand: the large window it is, at least as large as that gets, and all of it on the display.
        put_on(&window, area, scale, Some(body));
        inner().moved = None;
        tell_changed(app);
        return;
    }
    let display = compact::display_key(area);
    if inner().display.replace(display) != Some(display) {
        // Moved to another display: as small as that one allows, and the small bar goes with it.
        allow(&window, compact::local_work(area, unit_for(scale)));
        if let Some(bar) = app.get_webview_window(BAR) {
            put_on(&bar, area, scale, None);
        }
    }
    let places = {
        let mut inner = inner();
        inner.moved = None;
        if column {
            // The column's place is no place for the large window.
            return;
        }
        if inner.put.is_some_and(|put| place::same(put, body)) {
            return;
        }
        inner.put = Some(body);
        inner.places = compact::remember(&inner.places, display, body, None);
        inner.places.clone()
    };
    if let Some(state) = app.try_state::<crate::AppState>()
        && let Err(e) = write_places(&state.data_dir, &places)
    {
        eprintln!("[echoledger] the call window's place could not be kept: {e}");
    }
}

/// Their display is gone: the window goes to the nearest one, completely visible, and the bar with it, also a bar that
/// stands there alone because the page was given up.
fn keep_on_a_display<R: Runtime>(app: &AppHandle<R>) {
    let Some(was) = inner().display else { return };
    let Some(window) = app.get_webview_window(CALL).or_else(|| app.get_webview_window(BAR)) else { return };
    let (Some(desk), Some((at, size))) = (super::Desk::read(&window), super::frame_of(&window)) else { return };
    let Some(home) = place::new_home(&desk.rects(), was, super::centre(at, size)) else { return };
    let (area, scale) = desk.areas[home];
    let known = inner().places.iter().any(|spot| spot.display == compact::display_key(area));
    // Where it was left on that display before; else as it is, moved the least.
    let body = (!known || inner().side.is_some()).then(|| body_on(at, size, area, unit_for(scale)));
    eprintln!("[echoledger] the call window's display is gone: it goes to the nearest one");
    if window.label() == CALL {
        inner().before = None;
        put_on(&window, area, scale, body);
    }
    if let Some(bar) = app.get_webview_window(BAR) {
        put_on(&bar, area, scale, None);
    }
}

/// The places kept; none when there is no file, or one that cannot be read (the window opens in the middle then).
fn read_places(dir: &std::path::Path) -> Vec<FloatSpot> {
    std::fs::read(dir.join(PLACES_FILE)).ok().and_then(|bytes| serde_json::from_slice(&bytes).ok()).unwrap_or_default()
}

/// Written beside the file first, so a crash meanwhile never leaves half of it.
fn write_places(dir: &std::path::Path, places: &[FloatSpot]) -> std::io::Result<()> {
    let (file, tmp) = (dir.join(PLACES_FILE), dir.join(format!("{PLACES_FILE}.tmp")));
    std::fs::write(&tmp, serde_json::to_vec(places)?)?;
    std::fs::rename(tmp, file)
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The one test that uses the notes themselves: [`INNER`] is the whole app's.
    #[test]
    fn the_flag_decides_and_with_it_off_nothing_counts() {
        assert!(crate::ui_flags::KNOWN.contains(&FLAG));
        let call = |elapsed_ms: u64| {
            let now = crate::commands::RecordingState { active: true, mode: Some(crate::audio::RecordingMode::Call), elapsed_ms, ..Default::default() };
            serde_json::to_string(&now).unwrap()
        };
        // Off (the start): a recording, "Open again" and the X change nothing.
        assert!(!hear(&call(0), || true));
        note(Event::Open);
        assert_eq!(inner().call, Call::default());
        // On while a call runs: it waits for the next one.
        inner().on = true;
        inner().fresh = true;
        assert!(!hear(&call(60_000), || true));
        assert_eq!(inner().call, Call::default());
        assert!(!hear(r#"{"active":false}"#, || true) && !stands());
        assert!(hear(&call(200), || true), "a call starts");
        assert_eq!(inner().call, Call { recording: Recording::On, shows: Shows::Window, ..Default::default() });
        // Heard once, a long call goes on counting.
        assert!(!hear(&call(3_600_000), || true));
        assert_eq!(inner().call.shows, Shows::Window);
        // Closed, the small bar still stands for it: a choice to hide it in screen shares holds.
        let nowhere = std::path::Path::new("no such folder");
        let one = |runs| goal::Of { call: Some("one"), runs };
        goal::goal_now().starts(nowhere, "one");
        assert!(goal::goal_now().set(nowhere, one(Some("one")), "a lower price"));
        note(Event::Close);
        assert!(stands() && goal::goal_now().text(one(Some("one"))) == "a lower price");
        note(Event::Open);
        // After the call it stands on the window's page, and goes with it.
        note(Event::Recording(Recording::Off));
        assert_eq!(goal::goal_now().text(one(None)), "a lower price");
        note(Event::Close);
        assert!(*goal::goal_now() == goal::Goal::default() && !stands());
        // Typed for a call to come: the X leaves it, the end of the sign-in does not, nor the page it was typed on.
        let next = goal::Of { call: None, runs: None };
        note(Event::Open);
        assert!(goal::goal_now().set(nowhere, next, "a higher price"));
        note(Event::Close);
        assert_eq!(goal::goal_now().text(next), "a higher price");
        note(Event::Open);
        sign_in_ends();
        assert!(*goal::goal_now() == goal::Goal::default() && !stands());
        assert!(hear(&call(100), || true), "the next call starts");
        // Somebody signs in while a call is recorded: its window stays.
        sign_in_ends();
        // Looked at once: a second look in the same statement would wait for the first one for ever.
        let now = inner().call;
        assert_eq!((now.recording, now.shows), (Recording::On, Shows::Window));
        note(Event::Recording(Recording::Off));
        assert!(!stands(), "and goes as that call ends");
        let madad = include_str!("../../madad/mod.rs");
        let ends = &madad[madad.find("pub fn sign_in_ends() {").unwrap()..];
        assert!(ends[..ends.find("\n}\n").unwrap()].contains("crate::overlay::call::sign_in_ends();"));
        // "Never" in Settings: the next account's call has the small bar at once. It is asked as a call starts, not every second.
        assert!(hear(&call(100), || false), "the next account's own call");
        assert_eq!(inner().call.shows, Shows::Bar(Why::NotWanted));
        assert!(!hear(&call(1_100), || unreachable!()) && stands());
        // Off in the middle of a call: nothing is left, and what still comes in counts no more.
        note(Event::TurnedOff);
        assert!(!inner().on && !stands());
        assert_eq!(built_for(inner().call, true, true, false), (Stand::Gone, false));
        assert!(!hear(&call(3_601_000), || true));
        assert_eq!(inner().call, Call::default());
        inner().fresh = true;
        // Both places follow it: the app's start and every change of the flags.
        let lib = include_str!("../../lib.rs");
        assert_eq!(lib.matches("overlay::call::follow_flag(&handle, ").count(), 2);
        let flags = include_str!("../../ui_flags.rs");
        let announce = &flags[flags.find("pub fn announce(app: &AppHandle) {").unwrap()..];
        assert!(announce[..announce.find("\n}\n").unwrap()].contains("crate::overlay::call::follow_flag(app, flags.is_on(crate::overlay::call::FLAG));"));
        let code = include_str!("mod.rs");
        let follow = &code[code.find("pub fn follow_flag(").unwrap()..];
        assert!(follow.contains("if hear(event.payload(), || wanted(&starts)) {"), "the person's choice is asked");
        assert!(follow.find("if on == listens.is_some() {\n        return;").unwrap() < follow.find("listen_any").unwrap(), "off from the start, nothing listens and nothing is built");
    }

    #[test]
    fn the_wish_to_come_in_front_lasts_until_the_window_is_there_and_both_pages_are_watched() {
        let code = include_str!("mod.rs");
        let body = |head: &str| {
            let from = &code[code.find(head).unwrap_or_else(|| panic!("{head}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        // The window comes on later than its page draws (privacy reads its flag back first): the wish outlives that.
        let carry_out = body("fn carry_out<");
        assert!(carry_out.contains("if raise && come_in_front(app) {\n        inner().raise = false;"), "{carry_out}");
        assert!(body("fn come_in_front<").contains("is_visible().unwrap_or(false)) else { return false };"));
        // Windows: a small bar that stands alone hears of a dead browser process itself, before the look ends for want of
        // a window's page to watch.
        assert!(body("fn build<").contains("    #[cfg(windows)]\n    watch_process(&window);"), "for both windows");
        let look = body("fn look_at_page<");
        assert!(look.find("browser_ended(app).then_some(").unwrap() < look.find("None => return,").unwrap());
        assert!(look.find("look_at_bar(app, bar_failed);").unwrap() < look.find("None => return,").unwrap());
        assert!(look.find("look_at_bar(app, bar_failed);").unwrap() < look.find("let step = {").unwrap());
        // A bar whose page is gone counts as not drawn before anything else, so it takes no clicks and is off the screen,
        // and its page is loaded again in the same window: it is never taken down for that.
        let bar = body("fn look_at_bar<");
        assert!(bar.find("(inner.drawn.1, inner.lost.1) = (false, true);").unwrap() < bar.find("bar.reload()").unwrap(), "{bar}");
        assert!(!bar.contains("take_down("), "{bar}");
    }

    /// During a call a window is built anew only when nothing can load its page: the browser process ended, or a press on "Open
    /// again" loaded it in vain. Then the computer is calm first, and on Windows the building has an end.
    #[test]
    fn during_a_call_no_window_is_built_anew_when_its_page_can_be_loaded() {
        let code = include_str!("mod.rs");
        let code = &code[..code.find("#[cfg(test)]\nmod tests").unwrap()];
        let body = |head: &str| {
            let from = &code[code.find(head).unwrap_or_else(|| panic!("{head}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        assert_eq!(code.matches(" build(app, ").count(), 1, "one place builds");
        assert_eq!(code.matches("build_window(").count(), 3, "a Mac's, Windows' and any other system's");
        let carry_out = body("fn carry_out<");
        assert!(carry_out.contains("let waits = crate::page_life::builds_wait() || (label == BAR && !inner().bar.may_build(Instant::now()));\n                if !waits && let Err(e) = build(app, label) {"), "{carry_out}");
        // Every way that takes one down to build it again waits for the calm first.
        assert_eq!(code.matches("take_down(&").count(), 3, "it goes, the browser process ended, loading did not help");
        let ended = body("fn browser_ended<");
        assert!(ended.find("crate::page_life::wait_for_calm(app);").unwrap() < ended.find("take_down(&window)").unwrap(), "{ended}");
        let look = body("fn look_at_page<");
        assert!(look.find("crate::page_life::wait_for_calm(app);").unwrap() < look.find("take_down(&window);").unwrap(), "{look}");
        // So does a page that is to be loaded in a window that is not there any more: "Open again" after the browser process
        // took the kept window with it, or after it could not be built three times.
        assert!(look.contains("let Some(window) = app.get_webview_window(CALL) else {\n        if cfg!(windows) && matches!(step, Step::Load | Step::Build) {\n            crate::page_life::wait_for_calm(app);\n        }\n        return;\n    };"), "{look}");
        let build = body("fn build<");
        assert!(build.contains("limit::on_main(app, move |app| {\n            begins(&label);\n            build_window(app, &label)\n        })"), "{build}");
        // One that was not built in time: the next one waits for the calm too.
        let limit = include_str!("limit.rs");
        let on_main = &limit[limit.find("pub fn on_main<").unwrap()..limit.find("/// Lets go of the timer").unwrap()];
        assert!(on_main.contains("(!crate::page_life::builds_wait()).then(|| ends_within(WITHIN, || build(&on_main)))"), "{on_main}");
        assert!(on_main.contains("if matches!(built, Some(Err(_))) {\n            crate::page_life::wait_for_calm(&on_main);"), "{on_main}");
        // What the pages say goes on where the wait ends, and nobody has to press anything for it.
        assert!(body("pub fn may_build(").contains("NEWS.notify_one();"));
    }

    /// A build that waited for the main thread while another window had no answer there was never begun
    /// (`limit::on_main`: None). It is no failure of this window, and whoever ends the wait asks for it again.
    #[test]
    fn a_window_that_was_not_begun_has_failed_nothing_and_is_asked_for_again() {
        let code = include_str!("mod.rs");
        let code = &code[..code.find("#[cfg(test)]\nmod tests").unwrap()];
        let body = |head: &str| {
            let from = &code[code.find(head).unwrap_or_else(|| panic!("{head}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        let build = body("fn build<");
        // Not begun is not an error: `carry_out` counts only those.
        assert!(build.contains("let Some(built) = built else { return Ok(()) };\n        built?"), "{build}");
        assert!(!build.contains("limit::on_main(app, move |app| build_window(app, &label)).unwrap_or("), "{build}");
        // What a build notes of its page is noted as it begins, on every system, and nothing before.
        assert_eq!(build.matches("begins(").count(), 3, "a Mac's, Windows' and any other system's: {build}");
        for noted in ["inner.ended = false", "built_again(", "inner.bar.built(", "inner.loading = true"] {
            assert!(!build.contains(noted) && body("fn begins(").contains(noted), "{noted}");
        }
    }

    /// The computer is so busy that no window has an answer: each try holds the main thread for 20 s, and after each it is calm
    /// for 3 s. The app's three other windows are tried three times each beside the small bar. When the bar is tried, in
    /// seconds after the browser process ended; `counted`: also what was never begun counts as its failure.
    fn bar_is_tried(counted: bool, long: u64) -> Vec<u64> {
        let (t, secs) = (Instant::now(), Duration::from_secs);
        let (mut bar, mut others, mut tries) = (Bar::unbuilt(), 9, vec![]);
        bar.built(t);
        bar.drawn(t);
        bar.gone(t);
        // Calm for the first time; each round is one try, or a second in which nobody asks.
        let mut at = 3;
        while at < long {
            if bar.may_build(t + secs(at)) {
                tries.push(at);
                bar.built(t + secs(at));
                bar.gone(t + secs(at + 20));
            } else if others > 0 {
                others -= 1;
                // The bar's turn comes meanwhile: it is asked for, and stands behind the one that has no answer.
                if counted && (at..at + 20).any(|now| bar.may_build(t + secs(now))) {
                    bar.built(t + secs(at + 20));
                    bar.gone(t + secs(at + 20));
                }
            } else {
                at += 1;
                continue;
            }
            at += 23;
        }
        tries
    }

    #[test]
    fn the_small_bar_does_not_wait_minutes_for_what_other_windows_failed() {
        assert_eq!(bar_is_tried(false, 120), [3, 49, 95], "its own three tries in the first two minutes");
        assert!(bar_is_tried(true, 200).len() < 2, "what it was before: one try, and then nothing for minutes");
    }

    /// The computer is at its busiest as the window is given up, and the captions window takes its lines over in that moment.
    /// To build it there and without an end is the freeze of 27 December 2026: it is calm first, and the building has an end.
    #[test]
    fn the_captions_window_that_takes_over_waits_for_the_calm() {
        let code = include_str!("mod.rs");
        let place = &code[code.find("fn place_captions(").unwrap()..];
        let place = &place[..place.find("\n}\n").unwrap()];
        let calm = place.find("if gave_up && cfg!(windows) {\n        crate::page_life::wait_for_calm(app);\n    }");
        assert!(calm.is_some() && calm < place.find("super::set_overlay_visible(app, super::OVERLAY, own);"), "{place}");
        assert!(place.contains("let shows = inner.call.shows;\n        let gave_up = newly_given_up(&mut inner.failed, shows);"), "whichever way it was given up: {place}");
        // Once for each time it is given up, however often it is looked at, and again after a press on "Open again".
        let mut was = false;
        let looks = [Shows::Window, Shows::Bar(Why::Failed), Shows::Bar(Why::Failed), Shows::Window, Shows::Bar(Why::Failed), Shows::Nothing, Shows::Bar(Why::Closed), Shows::Bar(Why::NotWanted)];
        assert_eq!(looks.map(|shows| super::newly_given_up(&mut was, shows)), [false, true, false, false, true, false, false, false]);
        // The wait is what gives the building of every other window its end.
        let calm = include_str!("../../page_life.rs");
        let calm = &calm[calm.find("pub fn wait_for_calm<").unwrap()..];
        assert!(calm.find("WAITED.store(true").unwrap() < calm.find("std::thread::spawn(").unwrap());
    }

    /// Every try to build it fails after 20 s, and 3 s later the computer is calm again: how often it is tried in half an hour.
    fn tries_that_fail(shows: Shows, press_after: Option<Duration>) -> usize {
        let (t, mut at, mut watch, mut tries, mut press) = (Instant::now(), Duration::ZERO, None::<Watch>, 0, press_after);
        let mut call = Call { recording: Recording::On, shows, ..Default::default() };
        while at < Duration::from_secs(30 * 60) {
            if press.is_some_and(|press| at >= press) {
                (call, press) = (call.after(Event::Open), None);
            }
            // As `look_at_page` and `carry_out` do.
            let seen = call.shows == Shows::Window;
            let step = watch.as_mut().map_or(Step::Wait, |watch| if seen && watch.given_up() { watch.opened(t + at, false) } else { watch.tick(t + at, seen) });
            if step == Step::GiveUp {
                call = call.after(Event::Failed);
            }
            if super::built_for(call, true, true, watch.as_ref().is_some_and(Watch::given_up)).0 != Stand::Built {
                at += crash::ASK_EVERY;
                continue;
            }
            watch.get_or_insert_with(|| Watch::new(t + at)).built_again(t + at);
            tries += 1;
            at += Duration::from_secs(20);
            if watch.as_mut().is_some_and(|watch| watch.died(t + at, false) == Step::GiveUp) {
                call = call.after(Event::Failed);
            }
            at += Duration::from_secs(3);
        }
        tries
    }

    /// Each try holds the whole app until it is ended: a window that nobody looks at is not worth one after the other.
    #[test]
    fn a_window_that_cannot_be_built_waits_for_the_person_whether_it_was_open_or_closed() {
        for shows in [Shows::Window, Shows::Bar(Why::Closed), Shows::Bar(Why::NotWanted)] {
            let alone = tries_that_fail(shows, None);
            assert!((1..=crash::FAILURES).contains(&alone), "{shows:?}: {alone} tries");
            let pressed = tries_that_fail(shows, Some(Duration::from_secs(600)));
            assert!(pressed > alone && pressed <= alone + crash::FAILURES, "{shows:?}: opened, it is tried again: {alone}, then {pressed}");
        }
    }

    /// Windows: what WebView2 puts into a window whose page is gone, or what hung in it, is never seen.
    #[test]
    fn a_window_without_its_page_is_off_the_screen_until_the_new_one_has_drawn() {
        let code = include_str!("mod.rs");
        let body = |head: &str| {
            let from = &code[code.find(head).unwrap_or_else(|| panic!("{head}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        let carry_out = body("fn carry_out<");
        assert!(carry_out.find("off_without_page(app, call);").unwrap() < carry_out.find("show(app, label, wanted, drawn);").unwrap(), "first off the screen, then the rest");
        let off = body("fn off_without_page<");
        assert!(off.contains("if inner.drawn.0 && may_stand {\n            inner.lost.0 = false;"), "{off}");
        assert!(off.contains("if inner.drawn.1 {\n            inner.lost.1 = false;"), "{off}");
        assert!(off.contains("crate::privacy::without_page(app, label, lost);"), "the privacy service brings it back, its capture flag read first");
        let look = body("fn look_at_page<");
        assert!(look.contains("if matches!(step, Step::Load | Step::GiveUp) {\n            (inner.drawn.0, inner.lost.0) = (false, !ended);"), "{look}");
        assert!(body("fn take_down<").matches("inner.lost.").count() == 2, "a new window begins without it");
    }

    #[test]
    fn a_call_has_its_captions_in_one_window() {
        use super::draws_captions as draws;
        for shows in [Shows::Nothing, Shows::Window, Shows::Bar(Why::Closed)] {
            assert!(draws(true, false, shows), "{shows:?}: the captions window stays closed");
            assert!(!draws(false, false, shows), "{shows:?}: the switch is off");
            assert!(!draws(true, true, shows), "{shows:?}: a call from before the switch");
        }
        for why in [Why::Failed, Why::NotWanted] {
            assert!(!draws(true, false, Shows::Bar(why)), "{why:?}: nobody else shows them then");
        }
    }

    /// A call window that gives up, or whose switch goes off, in the middle of a call: the captions run on and are paid for.
    #[test]
    fn captions_that_lose_this_window_get_their_own_back_once() {
        use super::{captions_stand, draws_captions as draws};
        // What the captions window is told, look after look: (captions on, the switch, what shows).
        let told = |looks: &[(bool, bool, Shows)]| {
            let mut stand = None;
            looks.iter().filter_map(|&(captions, on, shows)| {
                let (now, own) = captions_stand(stand, captions, draws(on, false, shows));
                stand = now;
                own
            }).collect::<Vec<_>>()
        };
        let (open, closed, failed) = (Shows::Window, Shows::Bar(Why::Closed), Shows::Bar(Why::Failed));
        let gone = Shows::Nothing;
        assert_eq!(told(&[(true, true, open), (true, true, failed), (true, true, failed)]), [false, true], "given up: asked for once");
        assert_eq!(told(&[(true, true, open), (true, false, gone), (true, false, gone)]), [false, true], "the switch went off");
        assert_eq!(told(&[(true, true, failed), (true, true, open)]), [true, false], "opened again: the lines are back here");
        assert_eq!(told(&[(true, true, open), (true, true, closed), (true, true, open)]), [false], "closed by hand: no second window");
        assert_eq!(told(&[(false, true, open), (false, true, failed), (false, false, gone)]), [false; 0], "captions off: nothing comes");
        assert_eq!(told(&[(false, true, open), (true, true, failed)]), [true], "turned on as it gave up");
        // "Never" in Settings: the captions window as without this one, until the person opens this one.
        let quiet = Shows::Bar(Why::NotWanted);
        assert_eq!(told(&[(true, true, quiet), (true, true, quiet), (true, true, open), (true, true, closed)]), [true, false], "quiet, opened, closed");
        // The one task looks at it after each change.
        let code = include_str!("mod.rs");
        let follow = &code[code.find("async fn follow(").unwrap()..];
        let follow = &follow[..follow.find("\n}\n").unwrap()];
        assert!(follow.find("look_at_page(&app);").unwrap() < follow.find("place_captions(&app);").unwrap(), "{follow}");
    }

    #[test]
    fn both_windows_are_there_for_a_whole_call_and_no_page_runs_without_one() {
        let on = |shows| Call { recording: Recording::On, shows, ..Default::default() };
        // Windows before 2004: a closed window would be a black box over the shared screen for the rest of the call.
        let shows = [Shows::Window, Shows::Bar(Why::Closed), Shows::Bar(Why::Failed)];
        assert_eq!(shows.map(|shows| super::built_for(on(shows), false, false, false)), [(Stand::Built, true), (Stand::Gone, true), (Stand::Gone, true)]);
        assert_eq!(super::built_for(Call { recording: Recording::Off, shows: Shows::Window, ..Default::default() }, false, false, false), (Stand::Built, false));
        let built_for = |call| super::built_for(call, true, false, false);
        assert_eq!(built_for(Call::default()), (Stand::Gone, false));
        assert_eq!(built_for(on(Shows::Window)), (Stand::Built, true));
        assert_eq!(built_for(on(Shows::Bar(Why::Closed))), (Stand::Built, true), "closed: kept, so it is back at once");
        assert_eq!(built_for(on(Shows::Bar(Why::Failed))), (Stand::Gone, true), "given up: its page is let go");
        assert_eq!(built_for(Call { recording: Recording::Paused, shows: Shows::Window, ..Default::default() }), (Stand::Built, true));
        assert_eq!(built_for(Call { recording: Recording::Off, shows: Shows::Window, ..Default::default() }), (Stand::Built, false), "after the call, until it is closed");
        // Windows: given up it stays, off the screen, so nothing has to be built when the person opens it; every one of them.
        for stays in [true, false] {
            let built_for = |call| super::built_for(call, stays, true, false);
            assert_eq!(built_for(on(Shows::Bar(Why::Failed))), (Stand::Kept, true));
            assert_eq!(built_for(on(Shows::Window)), (Stand::Built, true));
            assert_eq!(built_for(on(Shows::Bar(Why::Closed))).0, if stays { Stand::Built } else { Stand::Gone });
            // Given up while it was closed: it waits as well, and one that is open is always built.
            let given_up = |shows| super::built_for(on(shows), stays, true, true).0;
            assert_eq!(given_up(Shows::Bar(Why::Closed)), if stays { Stand::Kept } else { Stand::Gone });
            assert_eq!(given_up(Shows::Window), Stand::Built);
            // No page runs without a call, whatever it was before.
            assert_eq!(built_for(on(Shows::Bar(Why::Failed)).after(Event::Recording(Recording::Off))), (Stand::Gone, false));
            assert_eq!(built_for(on(Shows::Bar(Why::Failed)).after(Event::TurnedOff)), (Stand::Gone, false));
        }
        assert_eq!(GIVEN_UP_STAYS, cfg!(windows));
    }

    #[test]
    fn each_page_may_only_do_what_its_own_buttons_do() {
        let own = [Does::Alive, Does::Close, Does::Enlarge, Does::Side, Does::Full, Does::OnTop, Does::NotOnTop];
        for does in own.into_iter().chain([Does::Ready]) {
            assert!(may(CALL, does), "{does:?}");
        }
        assert!(!may(CALL, Does::Open));
        assert!(may(BAR, Does::Ready) && may(BAR, Does::Open));
        for does in own {
            assert!(!may(BAR, does), "{does:?}");
        }
        for other in ["main", "overlay", "pill", "assist", ""] {
            for does in own.into_iter().chain([Does::Ready, Does::Open]) {
                assert!(!may(other, does), "{other} {does:?}");
            }
        }
    }

    /// The panel draws what the system says, so the page gets these names and no others.
    #[test]
    fn the_facts_reach_the_page_under_the_names_it_reads() {
        let facts = CallFacts { side: false, on_top: true, shown: false, stays_private: false, line: ShareLine::CouldNotHide, line_words: ShareLine::CouldNotHide.words() };
        let json = serde_json::to_value(facts).unwrap();
        assert_eq!(json, serde_json::json!({ "side": false, "onTop": true, "shown": false, "staysPrivate": false, "line": "could_not_hide", "lineWords": ShareLine::CouldNotHide.words() }));
        // One line for two windows: the one of which more must be said.
        assert_eq!(ShareLine::Private.max(ShareLine::CouldNotHide), ShareLine::CouldNotHide);
        assert_eq!(ShareLine::Visible.max(ShareLine::MayShow), ShareLine::Visible);
        assert_eq!([CALL, BAR].map(Pinned::of_label), [Some(Pinned::Call); 2], "one switch for both, and not the captions'");
    }

    #[test]
    fn nothing_in_this_folder_can_stop_or_pause_a_recording_or_hide_a_window() {
        for (file, code) in [("mod.rs", include_str!("mod.rs")), ("state.rs", include_str!("state.rs")), ("place.rs", include_str!("place.rs")), ("crash.rs", include_str!("crash.rs")), ("mac.rs", include_str!("mac.rs"))] {
            let run = code.split("#[cfg(test)]").next().unwrap();
            for never in ["actions::", ".capture", "stop_recording", "pause_recording", ".hide()", ".show()", ".set_focus()", "makeKey"] {
                // What runs may be read, and nothing else be done with it.
                let called = run.lines().filter(|line| !line.trim_start().starts_with("//")).any(|line| line.replace(".capture.info()", "").contains(never));
                assert!(!called, "{file} has {never}");
            }
        }
    }

    #[test]
    fn a_place_reads_back_as_it_was_put_on_every_scale() {
        for (area, unit) in [
            (WorkArea { x: 0, y: 25, w: 1512, h: 919 }, 1.0),
            (WorkArea { x: 1920, y: 0, w: 2560, h: 1392 }, 1.25),
            (WorkArea { x: -2880, y: 40, w: 2880, h: 1700 }, 1.5),
            (WorkArea { x: 0, y: 0, w: 3840, h: 2080 }, 2.0),
        ] {
            let body = place::first(compact::local_work(area, unit));
            let (at, size) = frame_on(body, area, unit);
            let physical = ((size.0 * unit).round() as u32, (size.1 * unit).round() as u32);
            assert_eq!(body_on(at, physical, area, unit), body, "{area:?} at {unit}");
        }
    }

    #[test]
    fn the_places_are_kept_in_a_file_and_a_broken_one_is_no_harm() {
        let dir = tempfile::tempdir().unwrap();
        assert_eq!(read_places(dir.path()), []);
        let places = compact::remember(&[], [0, 25, 1512, 919], Rect { x: 10.0, y: 20.0, width: 900.0, height: 700.0 }, None);
        write_places(dir.path(), &places).unwrap();
        assert_eq!(read_places(dir.path()), places);
        assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 1, "nothing is left beside it");
        for broken in ["", "{", "{}", "[1]", r#"[{"display":[0]}]"#] {
            std::fs::write(dir.path().join(PLACES_FILE), broken).unwrap();
            assert_eq!(read_places(dir.path()), [], "{broken}");
        }
    }
}
