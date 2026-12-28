//! `--smoke-test --call-window --stands <seconds>`: the call window stays open with a call of made-up lines and says once
//! a second how it stands, so a test from outside can make the screen smaller, end the page's process or take a picture.
//! `--words <lines>`, with it: numbered words in place of the made-up lines, each measured up to the screen ([`super::words`]).
//! `--slow <n>`: every limit of the call window's test is n times as long, for a computer that is kept busy on purpose.
//! `--changes`, alone: another person in the middle of the call, a second call, and the page's process ended ([`super::changes`]).
//! `--letters <percent>`: the window's page is that large, as Zoom in the app makes it. `--seen`: others would see the window
//! in a screen share, as after a press on its own switch, so a picture of the made-up call can be taken. `--urdu`: the window's
//! own words are Urdu and it stands from right to left.
//! `--again`, with `--stands`: its page is ended until the window is given up, and then "Open again" is pressed. `--browser`,
//! with it: the browser process under its windows is ended (Windows). `--closed`, with that: the window is closed before.
//!
//! EchoLedger Test only. In the app that people get none of these words does anything, and nobody ever sees a made-up line.

use std::sync::{Mutex, OnceLock};
use std::sync::mpsc::channel;
use std::time::{Duration, Instant};

use madad_record::input::{End, Input, Words};
use madad_record::record::{Captions, Side};
use serde_json::{Value, json};

use super::changes::CHANGES_ARG;
use crate::madad::door::Told;
use crate::madad::recorded::Recorded;
use crate::overlay::call;

pub const STANDS_ARG: &str = "--stands";
pub const BEFORE_ARG: &str = "--before";
pub const UNWATCHED_ARG: &str = "--unwatched";
pub const SLOW_ARG: &str = "--slow";
pub const WORDS_ARG: &str = "--words";
pub const LETTERS_ARG: &str = "--letters";
pub const SEEN_ARG: &str = "--seen";
pub const URDU_ARG: &str = "--urdu";
pub const AGAIN_ARG: &str = "--again";
pub const BROWSER_ARG: &str = "--browser";
pub const CLOSED_ARG: &str = "--closed";
/// Three hours and a little: the longest test of the list.
pub const MOST_SECONDS: u64 = 12_000;
pub const MOST_SLOW: u64 = 20;
/// More lines than three hours of talk have.
pub const MOST_LINES: u64 = 10_000;
/// The largest letters that Zoom gives (`lib/zoom.ts`).
pub const MOST_LETTERS: u64 = 200;

/// What was asked for beside the call window's own test.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Asked {
    pub stands: Option<Duration>,
    /// So many lines stand there before the words that are measured.
    pub words: Option<u64>,
    /// So many lines stand there before the call goes on with one every two seconds.
    pub before: u64,
    /// Nobody asks the page anything while it stands: what the test itself costs a page is not in it then.
    pub unwatched: bool,
    pub slow: u32,
    /// In percent.
    pub letters: Option<u32>,
    pub seen: bool,
    pub urdu: bool,
    pub changes: bool,
    pub does: Option<Does>,
}

/// What the test does to its own windows while they stand.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Does {
    /// "Open again", once the window was given up.
    Again,
    /// The browser process under the windows ends; `closed`: the window was closed before, and the small bar stands alone.
    Browser { closed: bool },
}

/// Reads the words (pure). A word without its number is a mistake that is said, never another test than the one asked for.
pub fn asked(args: impl IntoIterator<Item = String>, test_app: bool) -> Result<Asked, String> {
    let args: Vec<String> = args.into_iter().collect();
    let number = |name: &str, most: u64| -> Result<Option<u64>, String> {
        let Some(at) = args.iter().position(|arg| arg == name).filter(|_| test_app) else { return Ok(None) };
        let number = args.get(at + 1).and_then(|number| number.parse().ok()).filter(|number| (1..=most).contains(number));
        number.map(Some).ok_or_else(|| format!("{name} wants a whole number from 1 to {most}"))
    };
    let is_there = |name: &str| test_app && args.iter().any(|arg| arg == name);
    let asked = Asked {
        stands: number(STANDS_ARG, MOST_SECONDS)?.map(Duration::from_secs),
        words: number(WORDS_ARG, MOST_LINES)?,
        before: number(BEFORE_ARG, MOST_LINES)?.unwrap_or(0),
        unwatched: is_there(UNWATCHED_ARG),
        slow: number(SLOW_ARG, MOST_SLOW)?.unwrap_or(1) as u32,
        letters: number(LETTERS_ARG, MOST_LETTERS)?.map(|percent| percent as u32),
        seen: is_there(SEEN_ARG),
        urdu: is_there(URDU_ARG),
        changes: is_there(CHANGES_ARG),
        does: match (is_there(AGAIN_ARG), is_there(BROWSER_ARG), is_there(CLOSED_ARG)) {
            (false, false, false) => None,
            (true, false, false) => Some(Does::Again),
            (false, true, closed) => Some(Does::Browser { closed }),
            _ => return Err(format!("{AGAIN_ARG} stands alone, and {CLOSED_ARG} wants {BROWSER_ARG}")),
        },
    };
    if asked.does.is_some() && (asked.stands.is_none() || asked.words.is_some()) {
        return Err(format!("{AGAIN_ARG} and {BROWSER_ARG} want {STANDS_ARG} and no {WORDS_ARG}"));
    }
    if asked.words.is_some() && asked.stands.is_none() {
        return Err(format!("{WORDS_ARG} wants {STANDS_ARG}"));
    }
    if (asked.before > 0 || asked.unwatched) && (asked.stands.is_none() || asked.words.is_some()) {
        return Err(format!("{BEFORE_ARG} and {UNWATCHED_ARG} want {STANDS_ARG} and no {WORDS_ARG}"));
    }
    if asked.changes && asked.stands.is_some() { Err(format!("{CHANGES_ARG} and {STANDS_ARG} are two tests")) } else { Ok(asked) }
}

/// The recording the made-up call belongs to. It is no recording of the app's.
const RECORDING: &str = "smoke-made-up-call";
const LINE_EVERY: Duration = Duration::from_secs(2);
/// So long a line is spoken before it ends.
const SPOKEN: Duration = Duration::from_millis(1200);
const LOOK_EVERY: Duration = Duration::from_millis(100);
/// The page's own answer is not waited for longer.
const ANSWERS_WITHIN: Duration = Duration::from_millis(500);

/// Nobody said any of this.
const LINES: [(Side, &str, &str); 8] = [
    (Side::Them, "en", "This is a test of the window, and nobody said these words."),
    (Side::Me, "en", "Every line here is made up."),
    (Side::Them, "ar", "هذا اختبار للنافذة، ولم يقل أحد هذه الكلمات."),
    (Side::Me, "ur", "یہ کھڑکی کا امتحان ہے، یہ الفاظ کسی نے نہیں کہے۔"),
    (Side::Them, "en", "The first number is 4,500 and the second one is 12.5 percent, so a long line has to break into more than one row and still stay whole."),
    (Side::Me, "ar", "الرقم الأول 4,500 والرقم الثاني 12.5 بالمئة."),
    (Side::Them, "ur", "پہلا عدد 4,500 ہے اور دوسرا عدد 12.5 فیصد ہے۔"),
    (Side::Me, "en", "Then it begins again."),
];

/// Line `n` (from 0) while it is spoken, and as it ends (pure).
pub fn line(n: u64) -> (Input, Input) {
    line_at(n, n * LINE_EVERY.as_millis() as u64)
}

/// The same line at another place of the recording (pure).
pub fn line_at(n: u64, start_ms: u64) -> (Input, Input) {
    let (side, lang, text) = LINES[(n % LINES.len() as u64) as usize];
    let ear_line = n + 1;
    let mut fixed: Vec<String> = text.split(' ').map(str::to_owned).collect();
    let moving = fixed.split_off(fixed.len() / 2);
    let lang = Some(lang.to_owned());
    let spoken = Words { side, ear_line, start_ms, until_ms: None, fixed, moving, lang: lang.clone(), dialect: None, speaker: None, translation: None, ear1: None };
    let end = End {
        side,
        ear_line,
        start_ms,
        end_ms: start_ms + SPOKEN.as_millis() as u64,
        text: text.to_owned(),
        words: Vec::new(),
        conf: None,
        lang,
        dialect: None,
        speaker: None,
        echo: false,
        cut: false,
        sound: None,
        translation: None,
        ear1: None,
    };
    (Input::Words(spoken), Input::End(end))
}

/// How many lines are begun and how many have ended after `gone` (pure).
pub fn due(gone: Duration) -> (u64, u64) {
    let begun = (gone.as_millis() / LINE_EVERY.as_millis()) as u64 + 1;
    let within = Duration::from_millis((gone.as_millis() % LINE_EVERY.as_millis()) as u64);
    (begun, if within >= SPOKEN { begun } else { begun - 1 })
}

static SINCE: OnceLock<Instant> = OnceLock::new();

/// Whether the made-up call runs.
pub fn made_up_call_runs() -> bool {
    SINCE.get().is_some()
}

/// The language that was picked for the made-up call in its window.
static SPEAKS: Mutex<Option<String>> = Mutex::new(None);

pub fn speaks_now(language: Option<String>) {
    *SPEAKS.lock().unwrap_or_else(|p| p.into_inner()) = language;
}

/// Who the made-up call is with.
static WITH: Mutex<Option<String>> = Mutex::new(None);

pub fn with_now(name: String) {
    *WITH.lock().unwrap_or_else(|p| p.into_inner()) = Some(name);
}

/// How long the made-up call runs.
pub fn elapsed_ms() -> u64 {
    SINCE.get().map_or(0, |since| since.elapsed().as_millis() as u64)
}

/// Something ear 1 heard in it.
pub fn put(input: Input) {
    crate::madad::made_up_words(Told { recording: RECORDING.into(), input });
}

/// The made-up call, as the app would record it. `None` in every other start of the app.
pub fn made_up_recording() -> Option<Recorded> {
    made_up_call_runs().then(|| Recorded {
        recording: RECORDING.into(),
        paused: false,
        elapsed_ms: elapsed_ms(),
        captions: Captions::On,
        app: None,
        reads: crate::madad::languages::reads(RECORDING),
        speaks: SPEAKS.lock().unwrap_or_else(|p| p.into_inner()).clone(),
        with: WITH.lock().unwrap_or_else(|p| p.into_inner()).clone(),
        keeps_nothing: false,
    })
}

/// What the page says of itself, as text: an object would come in another shape on each system. The lines scroll in a list of
/// their own, above the strip and the bottom bar: `cut` are those that stand partly outside its left or right edge, `newest`
/// whether the end of the newest line of every list stands in it. A list draws its newest 60 lines (`lineList.ts`), so their
/// number alone says nothing in a long call: `told` is how many lines the page was told of ([`HEARS`]), `missing` where those
/// begin in the recording that should be drawn and are not (null: the page does not say which line is which), and `twice` how
/// many are drawn once more. React keeps a line's id beside what it draws of it. `times` are where the newest ones begin and
/// end, and `at` how old the call was at the newest message. It looks once a second, so it goes through the lines once and no
/// more: else it holds the page of a long call up itself. verdict.test.mjs and pageSays.test.tsx try it.
const PAGE: &str = r#"JSON.stringify((() => {
  const lines = [...document.querySelectorAll(".mdw-line")].map((line) => ({ box: line.closest(".mdb-box"), at: line.getBoundingClientRect() }));
  const idOf = (line) => {
    for (let at = line[Object.keys(line).find((key) => key.startsWith("__reactFiber$"))]; at; at = at.return) if (at.key) return at.key;
    return null;
  };
  const drawn = [...document.querySelectorAll(".mdw-line")].map(idOf);
  const told = Object.entries(window.smokeHeard?.times ?? {}).map(([id, [start, end]]) => ({ id, side: id.split("-")[0], start, end })).sort((a, b) => a.start - b.start);
  const [stands, from] = [new Set(drawn), {}];
  for (const { id, side, start } of told) if (stands.has(id)) from[side] ??= start;
  const lost = told.filter((line) => line.start >= (from[line.side] ?? 0) && !stands.has(line.id));
  const lasts = [...new Set(lines.map(({ box }) => box))].map((box) => [box?.getBoundingClientRect(), lines.findLast((line) => line.box === box).at]);
  return {
    told: told.length, missing: stands.has(null) ? null : lost.slice(-20).map(({ start }) => start), twice: drawn.length - stands.size,
    times: told.slice(-20).map(({ start, end }) => [start, end]), at: window.smokeHeard?.at ?? null,
    lines: lines.length, lang: document.documentElement.lang, wide: innerWidth, high: innerHeight, dots: devicePixelRatio,
    beyond: document.documentElement.scrollWidth > innerWidth,
    cut: lines.filter(({ box, at }) => {
      const list = box?.getBoundingClientRect();
      return !list || at.left < Math.max(list.left, 0) - 1 || at.right > Math.min(list.right, innerWidth) + 1;
    }).length,
    newest: lasts.length > 0 && lasts.every(([list, at]) => !!list && at.height > 0 && at.bottom > Math.max(list.top, 0) && at.bottom <= Math.min(list.bottom, innerHeight) + 1)
  };
})())"#;

/// Runs in the pages of the call window's test before any script of theirs: keeps what the core tells them, on its way to
/// the page's own ear. Messages of the call are counted, and of a line its place in the recording is kept. News is kept with its time and its yes or no, and so is what the
/// page writes to the console as a mistake: fixed sentences (`lib/callErrors.ts`).
const HEARS: &str = r#"(() => {
  const heard = window.smokeHeard = { messages: 0, newest: null, news: [], mistakes: [], times: {}, at: null };
  const { callbacks } = window.__TAURI_INTERNALS__ ?? {};
  if (!callbacks) return;
  const keep = (list, one) => { if (list.length < 40) list.push(one); };
  const set = callbacks.set.bind(callbacks);
  callbacks.set = (id, run) => set(id, (data) => {
    if (Number.isInteger(data?.index)) {
      heard.messages++;
      heard.newest = data.message?.seq ?? heard.newest;
      heard.at = data.message?.at_ms ?? heard.at;
      const told = data.message?.data ?? {};
      if (told.line_id && told.reason) delete heard.times[told.line_id];
      // A page that comes late gets the lines before it all at once, the newest first.
      for (const line of [told.line, ...(told.lines ?? [])]) if (line) heard.times[line.id] = [line.start_ms, line.end_ms ?? null];
    }
    else if (typeof data?.event === "string" && data.event !== "call:ask") keep(heard.news, [Math.round(performance.now()), data.event, typeof data.payload === "boolean" ? data.payload : null]);
    return run(data);
  });
  const error = console.error.bind(console);
  console.error = (...what) => { keep(heard.mistakes, String(what[0]).slice(0, 120)); error(...what); };
})();"#;

/// Has the pages of the call window's test keep what they hear ([`HEARS`]). Nothing in every other start of the app.
pub fn hears<'a, R: tauri::Runtime, M: tauri::Manager<R>>(builder: tauri::WebviewWindowBuilder<'a, R, M>) -> tauri::WebviewWindowBuilder<'a, R, M> {
    if super::tests_call_window() { builder.initialization_script(HEARS) } else { builder }
}

/// Begins to count the page's frames and its timer's turns.
const TICKS: &str = r#"(() => {
  const ticks = window.smokeTicks = { on: true, frames: 0, turns: 0, from: performance.now() };
  const frame = () => { if (ticks.on) { ticks.frames++; requestAnimationFrame(frame); } };
  const turn = () => { if (ticks.on) { ticks.turns++; setTimeout(turn, 50); } };
  requestAnimationFrame(frame);
  setTimeout(turn, 50);
})(); "[]""#;

/// Why a page shows no words, as it says so itself: whether it takes itself for hidden, whether it gets frames, what came to
/// it, and in which form it stands.
const ITSELF: &str = r#"JSON.stringify((() => {
  const ticks = window.smokeTicks ?? {};
  ticks.on = false;
  const count = (what) => document.querySelectorAll(what).length;
  return {
    visibility: document.visibilityState, focus: document.hasFocus(), counted_ms: Math.round(performance.now() - ticks.from), frames: ticks.frames, turns: ticks.turns,
    heard: window.smokeHeard ?? null, wide: innerWidth, high: innerHeight, dots: devicePixelRatio,
    boxes: count(".mdb-box"), lines: count(".mdw-line"),
    form: [...document.querySelectorAll("body [class]")].slice(0, 12).map((one) => one.getAttribute("class")).filter(Boolean),
    says: document.body.innerText.slice(0, 300)
  };
})())"#;

/// What the page says of itself after one more second.
pub fn page_itself(app: &tauri::AppHandle) -> Value {
    page_answers(app, TICKS);
    std::thread::sleep(Duration::from_secs(1));
    page_answers(app, ITSELF)
}

/// How many letters the page shows.
const LETTERS: &str = "JSON.stringify(document.body.innerText.trim().length)";
/// The page draws, or draws nothing any more, within this. How fast it does is no matter of this test.
const DRAWS_WITHIN: Duration = Duration::from_secs(2);

/// The open window shows something, closed its page is empty, and opened again it shows something again. What the core
/// notes of a window says nothing about that: it stood there open and drawn for a whole call, with an empty page in it.
pub fn page_comes_and_goes(app: &tauri::AppHandle, slow: u32) -> Result<(), String> {
    let shows = |wanted: bool, when: &str| {
        let from = Instant::now();
        while page_answers(app, LETTERS).as_u64().is_none_or(|letters| (letters > 0) != wanted) {
            if from.elapsed() > DRAWS_WITHIN * slow {
                let what = if wanted { "is empty" } else { "still shows something" };
                return Err(format!("the page of the call window {what} {when}. It says of itself {}", page_itself(app)));
            }
            std::thread::sleep(LOOK_EVERY / 10);
        }
        Ok(())
    };
    shows(true, "after it opened for the first time")?;
    for _ in 0..3 {
        call::press(false);
        shows(false, "after it was closed")?;
        call::press(true);
        shows(true, "after it was opened again")?;
    }
    super::say("ok: the page of the open window shows something, closed it is empty, opened again it is there again");
    Ok(())
}

/// The page's answer: JSON of a text that is JSON (pure). Null when it is anything else.
pub fn page_of(answer: &str) -> Value {
    serde_json::from_str::<String>(answer).ok().and_then(|text| serde_json::from_str(&text).ok()).unwrap_or(Value::Null)
}

/// What the page answers to `asks`, a text that is JSON. Null when it does not.
pub fn page_answers(app: &tauri::AppHandle, asks: &str) -> Value {
    use tauri::Manager;
    let Some(window) = app.get_webview_window(call::CALL) else { return Value::Null };
    let (tell, told) = channel();
    if window.eval_with_callback(asks, move |answer| drop(tell.send(answer))).is_err() {
        return Value::Null;
    }
    // A page whose process is gone never answers.
    told.recv_timeout(ANSWERS_WITHIN).map_or(Value::Null, |answer| page_of(&answer))
}

/// What the main window keeps for the others when the person chooses Urdu (`i18n/language.ts`). They hear of it by themselves;
/// the page that wrote it does not, so it is told. It stays in the test's own folder.
const URDU: &str = r#"(() => {
  localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
  dispatchEvent(new StorageEvent("storage", { key: "echoledger-language" }));
})(); "[]""#;
const IS_URDU: &str = r#"JSON.stringify(document.documentElement.lang === "ur" && document.documentElement.dir === "rtl")"#;

/// Gives the window's page letters of this size, by the call that Zoom in the app makes, and lets others see the window.
pub fn dress(app: &tauri::AppHandle, asked: Asked) -> Result<(), String> {
    use tauri::Manager;
    if asked.urdu {
        page_answers(app, URDU);
        let from = Instant::now();
        while page_answers(app, IS_URDU) != Value::Bool(true) {
            if from.elapsed() > DRAWS_WITHIN * asked.slow {
                return Err("the window does not speak Urdu".into());
            }
            std::thread::sleep(LOOK_EVERY);
        }
    }
    if let Some(percent) = asked.letters {
        let window = app.get_webview_window(call::CALL).ok_or("there is no window to give larger letters")?;
        window.set_zoom(f64::from(percent) / 100.0).map_err(|why| format!("the letters did not change: {why}"))?;
    }
    if asked.seen {
        crate::privacy::set_shown_in_shares(app, crate::privacy::share::Pinned::Call, true).map_err(|why| format!("nobody would see the window: {why}"))?;
    }
    Ok(())
}

/// The made-up call begins: from here on its record is there, whatever the switch says ([`made_up_call_runs`]). It is asked
/// for at once, because a call that is five seconds old when it is first heard of is left alone.
pub fn begin_made_up_call(app: &tauri::AppHandle) {
    use tauri::Manager;
    SINCE.get_or_init(Instant::now);
    crate::madad::follow_flag(app, crate::ui_flags::cached(&app.state::<crate::AppState>()).is_on(crate::madad::FLAG));
}

/// The windows stand for so long before something is done to them.
const STAND_FIRST: Duration = Duration::from_secs(5);

/// Does it, and says when. On a thread of its own: how the windows stand is said every second all the while.
fn does_to_windows(app: &tauri::AppHandle, does: Does) -> Result<(), String> {
    use crate::overlay::call::state::{Shows, Why};
    use tauri::Manager;
    std::thread::sleep(STAND_FIRST);
    match does {
        Does::Again => {
            let (from, mut ends, mut pages) = (Instant::now(), 0, 0);
            loop {
                let now = call::standing();
                if now.shows == Shows::Bar(Why::Failed) {
                    break;
                }
                // Each page once, as soon as it is there.
                if now.drawn.0 && now.pages > pages {
                    pages = now.pages;
                    ends += u32::from(call::kill_page(app));
                }
                if from.elapsed() > GIVEN_UP_WITHIN {
                    return Err(format!("its page was ended {ends} times, and the window was never given up ({now:?})"));
                }
                std::thread::sleep(LOOK_EVERY);
            }
            super::say(&format!("  the window was given up after its page was ended {ends} times"));
            std::thread::sleep(BEFORE_THE_PRESS);
            super::say(&format!("  {PRESSED}"));
            call::press(true);
        }
        Does::Browser { closed } => {
            if closed {
                call::press(false);
                std::thread::sleep(Duration::from_secs(2));
            }
            let windows: Vec<_> = call::WINDOWS.iter().filter_map(|label| app.get_webview_window(label)).collect();
            let ended = crate::page_life::end(&windows, crate::page_life::Under::Browser)?;
            if ended == 0 {
                return Err("there was no browser process to end".into());
            }
            super::say(&format!("  {BROWSER_ENDED}"));
        }
    }
    Ok(())
}

/// Three ends within a minute, or a minute without a page: on a computer that is kept busy both together.
const GIVEN_UP_WITHIN: Duration = Duration::from_secs(120);
/// Between giving it up and the press: the test from outside begins to keep the computer busy.
const BEFORE_THE_PRESS: Duration = Duration::from_secs(5);
/// What the test from outside listens for (`scripts/madad-real-window/verdict.mjs`).
const PRESSED: &str = "\"Open again\" is pressed now";
const BROWSER_ENDED: &str = "the browser process under the windows was ended now";

/// Runs the made-up call for `stands` and says every second how the window stands, one line of JSON behind "stands ".
/// `tell` is the recorder's news, as in the test itself.
pub fn keep_standing(app: &tauri::AppHandle, stands: Duration, asked: Asked, tell: &dyn Fn(bool)) -> Result<(), String> {
    if asked.before > 0 {
        let from = Instant::now();
        super::words::stand_before(asked.before, asked.slow, tell)?;
        super::say(&format!("  {} lines stand there after {} ms", asked.before, from.elapsed().as_millis()));
    }
    // The next line comes behind all of those.
    let line = |n: u64| line_at(asked.before + n, asked.before + n * LINE_EVERY.as_millis() as u64);
    // Whoever ends it from outside ends this one, and not the pages of the other windows (scripts/madad-real-window, killed).
    #[cfg(target_os = "macos")]
    if let Some(process) = call::page_process(app) {
        super::say(&format!("  its page is drawn by process {process}"));
    }
    if let Some(does) = asked.does {
        let app = app.clone();
        std::thread::spawn(move || {
            if let Err(problem) = does_to_windows(&app, does) {
                super::say(&format!("  not done: {problem}"));
            }
        });
    }
    let (from, watch) = (Instant::now(), super::freezes::Watch::begin());
    let (mut begun, mut ended, mut second) = (0, 0, 0);
    while from.elapsed() < stands {
        let (begin, end) = due(from.elapsed());
        while begun < begin || ended < end {
            if ended < begun {
                put(line(ended).1);
                ended += 1;
            } else {
                put(line(begun).0);
                begun += 1;
            }
        }
        if from.elapsed().as_secs() >= second {
            tell(true);
            let mut now = call::how_it_stands(app);
            now["second"] = json!(second);
            now["said"] = json!(asked.before + begun);
            now["machine"] = watch.machine();
            if !asked.unwatched {
                (now["page"], now["late"]) = (page_answers(app, PAGE), watch.page(app));
            }
            super::say(&format!("stands {now}"));
            second = from.elapsed().as_secs() + 1;
        }
        std::thread::sleep(LOOK_EVERY);
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(more: &str) -> Vec<String> {
        format!("app --smoke-test --call-window {more}").split_whitespace().map(str::to_owned).collect()
    }

    #[test]
    fn the_words_are_read_in_the_test_app_and_do_nothing_in_the_one_people_get() {
        let ordinary = Asked { stands: None, words: None, before: 0, unwatched: false, slow: 1, letters: None, seen: false, urdu: false, changes: false, does: None };
        let ninety = Asked { stands: Some(Duration::from_secs(90)), ..ordinary };
        assert_eq!(asked(args(""), true), Ok(ordinary));
        assert_eq!(asked(args("--stands 90 --slow 4"), true), Ok(Asked { slow: 4, ..ninety }));
        assert_eq!(asked(args("--slow 4"), true), Ok(Asked { slow: 4, ..ordinary }));
        assert_eq!(asked(args("--stands 90 --letters 200 --seen"), true), Ok(Asked { letters: Some(200), seen: true, ..ninety }));
        assert_eq!(asked(args("--stands 90 --urdu"), true), Ok(Asked { urdu: true, ..ninety }));
        assert_eq!(asked(args("--changes --slow 4"), true), Ok(Asked { changes: true, slow: 4, ..ordinary }));
        assert_eq!(asked(args("--stands 90 --words 3000"), true), Ok(Asked { words: Some(3000), ..ninety }));
        assert_eq!(asked(args("--stands 90 --before 5400 --unwatched"), true), Ok(Asked { before: 5400, unwatched: true, ..ninety }));
        assert_eq!(asked(args("--stands 90 --again"), true), Ok(Asked { does: Some(Does::Again), ..ninety }));
        assert_eq!(asked(args("--stands 90 --browser"), true), Ok(Asked { does: Some(Does::Browser { closed: false }), ..ninety }));
        assert_eq!(asked(args("--stands 90 --browser --closed"), true), Ok(Asked { does: Some(Does::Browser { closed: true }), ..ninety }));
        for more in [
            "--again", "--browser", "--stands 90 --closed", "--stands 90 --again --browser", "--stands 90 --again --closed", "--stands 90 --words 10 --again",
            "--stands", "--stands 0", "--stands -5", "--stands soon", "--stands --slow 4", "--stands 12001", "--slow 21", "--letters", "--letters 201", "--letters large",
            "--words 3000", "--stands 90 --words", "--stands 90 --words 10001", "--stands 90 --changes",
            "--before 3000", "--stands 90 --before", "--stands 90 --before 10001", "--stands 90 --words 10 --before 10", "--unwatched", "--changes --unwatched",
        ] {
            assert!(asked(args(more), true).is_err(), "{more}: a mistake is said, and no other test runs in its place");
            assert_eq!(asked(args(more), false), Ok(ordinary), "{more}");
        }
        assert_eq!(asked(args("--stands 90 --slow 4 --letters 200 --seen --words 10 --before 10 --unwatched --urdu --changes --again --browser"), false), Ok(ordinary));
    }

    #[test]
    fn a_line_is_spoken_and_ends_with_the_same_words_and_the_next_one_comes_after_it() {
        assert_eq!([0, 1199, 1200, 1999, 2000, 3200].map(|ms| due(Duration::from_millis(ms))), [(1, 0), (1, 0), (1, 1), (1, 1), (2, 1), (2, 2)]);
        for n in 0..2 * LINES.len() as u64 {
            let (Input::Words(spoken), Input::End(end)) = line(n) else { panic!("a line is words and an end") };
            assert_eq!([spoken.fixed, spoken.moving].concat().join(" "), end.text);
            assert_eq!((spoken.ear_line, spoken.start_ms, end.ear_line, end.start_ms), (n + 1, n * 2000, n + 1, n * 2000));
            assert!(end.end_ms < (n + 1) * 2000);
        }
    }

    #[test]
    fn the_page_answers_with_text_and_everything_else_is_no_answer() {
        assert_eq!(page_of(r#""{\"lines\":3,\"wide\":1024}""#), json!({ "lines": 3, "wide": 1024 }));
        for other in ["", "null", "{}", "3", r#""not json""#] {
            assert_eq!(page_of(other), Value::Null, "{other}");
        }
    }

    /// The page is asked for its sign of life four times a second: that would fill the list and say nothing.
    #[test]
    fn what_the_page_hears_is_kept_only_in_the_test_and_without_the_core_s_steady_question() {
        assert!(HEARS.contains(&format!("data.event !== \"{}\"", call::ASK_EVENT)));
        assert!(!super::super::tests_call_window(), "this is no such test, so no page gets the script");
        let build = include_str!("../overlay/call/mod.rs");
        assert_eq!(build.matches("crate::smoke::stands::hears(crate::smoke::isolate(").count(), 1, "both windows of the call are built in one place");
    }

    #[test]
    fn there_is_no_made_up_call_until_the_test_begins_one() {
        assert!(!made_up_call_runs() && made_up_recording().is_none());
    }
}
