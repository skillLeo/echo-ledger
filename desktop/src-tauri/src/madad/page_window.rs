//! Check and Send of one call in a window of EchoLedger's own (flag `md_page`; docs/MADAD_API.md, "Check and Send in a window of the
//! app"), so nobody has to sign in on the web first. Whatever does not work closes it, and the browser opens as before.
//!
//! The window shows a page of the server, so it is trusted with nothing: it has no capability (no command of the app answers it), no
//! cookie or storage that outlives it, and it goes nowhere but to the pages of that one call ([`leads`]). WhatsApp opens in the browser.
//!
//! The recording knows nothing of this window. When a call starts, the call window comes in front of it ([`call_starts`]). Its address is
//! a key for a minute: it is in no log and in no error here.

use std::path::PathBuf;
use std::sync::{Mutex, MutexGuard};
use std::time::Duration;

use base64::Engine;
use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use ring::rand::{SecureRandom, SystemRandom};
use serde_json::{Value, json};
use tauri::webview::{DownloadEvent, NewWindowResponse, PageLoadEvent};
use tauri::{AppHandle, Manager, Runtime, Url, WebviewUrl, WebviewWindowBuilder, WindowEvent};

use super::after::refused;
use crate::AppState;
use crate::error::{AppError, AppResult};
use crate::overlay::call::{self, CALL};

/// The window's label.
pub const PAGE: &str = "call-page";

/// The door of the window's pages on the server, and all that is behind it.
const DOOR: &str = "/madad/window";
/// The person is done with the page. Nothing is there: being led there is the message.
const CLOSED: &str = "/madad/window/closed";
/// It cannot go on in a window: signed out, deleted, switched off, too late, or an error.
const OVER: &str = "/madad/window/over";
const WHATSAPP: [&str; 3] = ["wa.me", "api.whatsapp.com", "web.whatsapp.com"];

/// How long the server may take to give the address, and the window to show the page. Then it is the browser's turn.
const ASKS_FOR: Duration = Duration::from_secs(5);
const OPENS_WITHIN: Duration = Duration::from_secs(10);
/// The least room the page needs.
const LEAST: (f64, f64) = (420.0, 600.0);

/// Where a step of the page leads (pure).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Leads {
    /// A page of this call, or its door.
    On,
    Closed,
    Over,
    /// An address of WhatsApp, for the browser.
    WhatsApp,
    Nowhere,
}

/// `own`: the address the window was opened with. The server decides once more which call it is; here nothing else of the site opens.
pub fn leads(own: &Url, to: &Url) -> Leads {
    if to.origin() == own.origin() && to.username().is_empty() && to.password().is_none() {
        return match to.path() {
            CLOSED => Leads::Closed,
            OVER => Leads::Over,
            DOOR => Leads::On,
            path if path.starts_with(DOOR) && path[DOOR.len()..].starts_with('/') => Leads::On,
            _ => Leads::Nowhere,
        };
    }
    let is_whatsapp = to.scheme() == "https" && to.port().is_none() && to.username().is_empty() && to.password().is_none() && to.host_str().is_some_and(|host| WHATSAPP.contains(&host));
    if is_whatsapp { Leads::WhatsApp } else { Leads::Nowhere }
}

/// Whether this is the page as a file (pure): the only thing that may be saved out of the window.
pub fn is_file(own: &Url, url: &Url) -> bool {
    leads(own, url) == Leads::On && url.path().rsplit_once("/file/").is_some_and(|(before, kind)| before.starts_with("/madad/window/pages/") && matches!(kind, "pdf" | "word"))
}

/// Whether it is behind the door (pure): from here on the window has done what it was opened for.
fn is_inside(own: &Url, at: &Url) -> bool {
    leads(own, at) == Leads::On && at.path() != DOOR
}

/// The address to open (pure): the server's own door with its secret behind the "#", never what an answer names besides. None: no address.
pub fn address(server: &str, page: &str, lang: &str) -> Option<Url> {
    let secret = page.strip_prefix(DOOR)?.strip_prefix('#')?;
    if secret.len() < 40 || !secret.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_') {
        return None;
    }
    let mut at = Url::parse(server.trim()).ok()?;
    let is_here = matches!(at.host_str(), Some("localhost" | "127.0.0.1"));
    if !(at.scheme() == "https" || at.scheme() == "http" && is_here) || at.path() != "/" {
        return None;
    }
    at.set_path(DOOR);
    at.set_query(Some(&format!("lang={}", ["en", "ar", "ur"].into_iter().find(|known| *known == lang).unwrap_or("en"))));
    at.set_fragment(Some(secret));
    Some(at)
}

/// What only this window knows, and what the server is told of it beforehand.
fn proof() -> AppResult<(String, String)> {
    let mut bytes = [0u8; 32];
    SystemRandom::new().fill(&mut bytes).map_err(|_| refused("failed", "The page could not be opened."))?;
    let proof = URL_SAFE_NO_PAD.encode(bytes);
    let hash = hash(&proof);
    Ok((proof, hash))
}

fn hash(proof: &str) -> String {
    ring::digest::digest(&ring::digest::SHA256, proof.as_bytes()).as_ref().iter().map(|byte| format!("{byte:02x}")).collect()
}

/// (pure) Handed to the door, and to no page behind it.
fn hands_over(proof: &str, copy: bool) -> String {
    format!("if (location.pathname === {}) window.madadWindow = {};", json!(DOOR), json!({ "proof": proof, "how": if copy { "pdf" } else { "" } }))
}

/// The window that is open, and the page the browser would open in its place.
struct Open {
    number: u64,
    inside: bool,
    session: String,
    lang: String,
    copy: bool,
}

/// The number counts on with every opening and every [`close`], so what is still on its way for an older window, or for the account before,
/// means nothing any more.
static OPEN: Mutex<(u64, Option<Open>)> = Mutex::new((0, None));

fn open_now() -> MutexGuard<'static, (u64, Option<Open>)> {
    OPEN.lock().unwrap_or_else(|p| p.into_inner())
}

/// Somebody wants a page: the number of this opening, before the server is asked.
fn wants() -> u64 {
    let mut open = open_now();
    open.0 += 1;
    open.0
}

/// Notes the window of this opening. False: EchoLedger was locked meanwhile, another account came, or another page was wanted.
fn opens(number: u64, session: &str, lang: &str, copy: bool) -> bool {
    let mut open = open_now();
    if open.0 != number {
        return false;
    }
    open.1 = Some(Open { number, inside: false, session: session.into(), lang: lang.into(), copy });
    true
}

/// Whether this window is still wanted.
fn is_open(number: u64) -> bool {
    open_now().1.as_ref().is_some_and(|open| open.number == number)
}

/// Everything before this moment is void.
fn all_end() {
    let mut open = open_now();
    open.0 += 1;
    open.1 = None;
}

/// Takes the note away, once: whoever gets it closes the window.
fn ends(number: u64, only_outside: bool) -> Option<Open> {
    open_now().1.take_if(|open| open.number == number && !(only_outside && open.inside))
}

fn came_in(number: u64) {
    if let Some(open) = open_now().1.as_mut().filter(|open| open.number == number) {
        open.inside = true;
    }
}

/// One window is built at a time, so what an older opening cleans up is never the window of a newer one.
static BUILDS: tokio::sync::Mutex<()> = tokio::sync::Mutex::const_new(());

/// Opens it. False: nothing is on the screen, and the browser can do it. An error: nothing may open, because EchoLedger was locked,
/// another account came or another page was wanted while this was on its way.
pub async fn open(app: &AppHandle, session: &str, lang: &str, copy: bool) -> AppResult<bool> {
    let number = wants();
    let asked = asks(app, session, lang).await;
    let _one = BUILDS.lock().await;
    let is_there = match asked {
        Ok((at, proof)) if opens(number, session, lang, copy) => in_window(app, number, at, hands_over(&proof, copy)).await,
        _ => false,
    };
    let is_locked = crate::commands::ensure_unlocked(&app.state::<AppState>());
    if open_now().0 != number || is_locked.is_err() {
        if ends(number, false).is_some() {
            destroy(app);
        }
        is_locked?;
        return Err(refused("failed", "The page could not be opened."));
    }
    Ok(is_there)
}

/// The address for this one opening, and the proof that belongs to it.
async fn asks(app: &AppHandle, session: &str, lang: &str) -> AppResult<(Url, String)> {
    let failed = || refused("failed", "The page could not be opened.");
    let state = app.state::<AppState>();
    if !crate::my_account::safe_id(session) {
        return Err(failed());
    }
    let server = state.settings().server_url.ok_or(AppError::NotPaired)?;
    let (proof, hash) = proof()?;
    let (api, path, body) = (state.api()?, format!("calls/{session}/page-address"), json!({ "proof": hash }));
    let at = address_from(api.people(reqwest::Method::POST, &path, Some(&body)), ASKS_FOR, &server, lang).await?;
    Ok((at, proof))
}

/// What the server answers in time. Without internet, with a slow server or an answer that is no address there is none.
async fn address_from(asked: impl Future<Output = AppResult<Value>>, within: Duration, server: &str, lang: &str) -> AppResult<Url> {
    let failed = || refused("failed", "The page could not be opened.");
    let answer = tokio::time::timeout(within, asked).await.map_err(|_| failed())??;
    address(server, answer.get("page").and_then(Value::as_str).unwrap_or_default(), lang).ok_or_else(failed)
}

async fn in_window(app: &AppHandle, number: u64, at: Url, script: String) -> bool {
    destroy(app); // the page before this one
    let handle = app.clone();
    // On a blocking thread, as every window here: the build waits for the main thread.
    let built = tauri::async_runtime::spawn_blocking(move || build(&handle, at, &script, number)).await.unwrap_or(false);
    // Closed while it was built, there was no window yet to take away.
    if !built || !is_open(number) || crate::privacy::off_now(app, PAGE) {
        ends(number, false);
        destroy(app);
        return false;
    }
    // A call that began while the page was on its way found no window to put back.
    if call::runs() {
        call_starts(app);
    }
    let handle = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(OPENS_WITHIN).await;
        // Slow, no connection, or nothing came: the browser. A page that is there stays, however slow the next one is.
        over(&handle, number, true);
    });
    true
}

fn build(app: &AppHandle, at: Url, script: &str, number: u64) -> bool {
    // The one before goes first: two windows cannot have one label.
    for _ in 0..50 {
        if app.get_webview_window(PAGE).is_none() {
            break;
        }
        std::thread::sleep(Duration::from_millis(20));
    }
    let is_call = call::runs();
    let (handle, own, saves) = (app.clone(), at.clone(), at.clone());
    let (loads, saved) = (at.clone(), Mutex::new(None));
    let builder = crate::smoke::isolate(WebviewWindowBuilder::new(app, PAGE, WebviewUrl::External(at)))
        .title("EchoLedger")
        .inner_size(LEAST.0, LEAST.1)
        .min_inner_size(LEAST.0, LEAST.1)
        .always_on_top(!is_call)
        .visible(false)
        .incognito(true)
        .initialization_script(script)
        .on_navigation(move |to| may_go(&handle, number, &own, to))
        .on_new_window(|_, _| NewWindowResponse::Deny)
        .on_page_load(move |_, load| {
            if load.event() == PageLoadEvent::Finished && is_inside(&loads, load.url()) {
                came_in(number);
            }
        })
        .on_download(move |webview, event| may_save(webview.app_handle(), &saves, &saved, event));
    let Ok(window) = crate::privacy::window(app, builder, PAGE, crate::privacy::kind_for(PAGE), |b| b) else { return false };
    crate::native_feel::quiet_browser(&window);
    // Closed with the system's own button: no browser opens for it later.
    window.on_window_event(move |event| {
        if matches!(event, WindowEvent::Destroyed) {
            ends(number, false);
        }
    });
    // Where the call window is, as large as it is. While a call runs that place is the captions', and what is typed stays where it goes.
    if is_call {
        let _ = window.center();
        return true;
    }
    if let Some(call) = app.get_webview_window(CALL)
        && let (Ok(place), Ok(size), Ok(scale)) = (call.outer_position(), call.inner_size(), call.scale_factor())
    {
        let size = size.to_logical::<f64>(scale);
        let _ = window.set_size(tauri::LogicalSize::new(size.width.max(LEAST.0), size.height.max(LEAST.1)));
        let _ = window.set_position(place);
    } else {
        let _ = window.center();
    }
    let _ = window.set_focus();
    true
}

/// A step of the page: only one to a page of this call is taken in the window.
fn may_go(app: &AppHandle, number: u64, own: &Url, to: &Url) -> bool {
    let leads = leads(own, to);
    match leads {
        Leads::On => return true,
        Leads::Closed => later(app, move |app| if ends(number, false).is_some() { destroy(app) }),
        Leads::Over => later(app, move |app| over(app, number, false)),
        Leads::WhatsApp => {
            let to = to.to_string();
            later(app, move |app| in_browser(app, &to));
        }
        Leads::Nowhere => {}
    }
    false
}

/// A file from the page: only the page itself, and once it is in Downloads it is shown there, as nothing else says so.
fn may_save(app: &AppHandle, own: &Url, saved: &Mutex<Option<PathBuf>>, event: DownloadEvent<'_>) -> bool {
    let mut saved = saved.lock().unwrap_or_else(|p| p.into_inner());
    match event {
        DownloadEvent::Requested { url, destination } => {
            let is_ours = is_file(own, &url);
            *saved = is_ours.then(|| destination.clone());
            return is_ours;
        }
        DownloadEvent::Finished { success: true, .. } => {
            if let Some(file) = saved.take() {
                later(app, move |app| shows(app, file));
            }
        }
        _ => {}
    }
    true
}

/// Not on the thread that asks: the web view waits for its answer, and the main thread for nobody.
fn later(app: &AppHandle, work: impl FnOnce(&AppHandle) + Send + 'static) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move { work(&app) });
}

/// It cannot go on in the window: that closes, and the browser opens the same page. Once, whoever says it first.
fn over(app: &AppHandle, number: u64, only_outside: bool) {
    let Some(open) = ends(number, only_outside) else { return };
    destroy(app);
    if crate::commands::ensure_unlocked(&app.state::<AppState>()).is_ok() {
        let _ = super::what_now::open_page(app, &open.session, &open.lang, open.copy);
    }
}

fn in_browser(app: &AppHandle, url: &str) {
    use tauri_plugin_opener::OpenerExt;
    let _ = app.opener().open_url(url, None::<&str>);
}

fn shows(app: &AppHandle, file: PathBuf) {
    use tauri_plugin_opener::OpenerExt;
    let _ = app.opener().reveal_item_in_dir(file);
}

fn destroy<R: Runtime>(app: &AppHandle<R>) {
    if let Some(window) = app.get_webview_window(PAGE) {
        let _ = window.destroy();
    }
}

/// EchoLedger locks, or another account comes: the page of this one goes, and no browser opens for it.
pub fn close<R: Runtime>(app: &AppHandle<R>) {
    all_end();
    destroy(app);
}

/// A call starts: the captions come in front. The page stays, with what is written in it (not by the window library, which would hide it
/// on Windows).
pub fn call_starts<R: Runtime>(app: &AppHandle<R>) {
    if let Some(window) = app.get_webview_window(PAGE) {
        let _ = call::keep_on_top(&window, false);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const SECRET: &str = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJ-_01234";

    fn own() -> Url {
        address("https://echo.example/", &format!("{DOOR}#{SECRET}"), "ur").unwrap()
    }

    fn to(url: &str) -> Leads {
        leads(&own(), &Url::parse(url).unwrap())
    }

    #[test]
    fn the_window_opens_only_the_door_of_the_person_s_own_server() {
        assert_eq!(own().as_str(), format!("https://echo.example/madad/window?lang=ur#{SECRET}"));
        assert_eq!(address("http://127.0.0.1:8000", &format!("{DOOR}#{SECRET}"), "x&how=1").unwrap().as_str(), format!("http://127.0.0.1:8000/madad/window?lang=en#{SECRET}"));
        for page in ["", DOOR, "/madad/window#short", "/app#", "https://other.example/madad/window#", "//other.example/madad/window#", "/madad/window/calls/1/page#"] {
            assert!(address("https://echo.example", &format!("{page}{}", if page.ends_with('#') { SECRET } else { "" }), "en").is_none(), "{page}");
        }
        assert!(address("https://echo.example", &format!("{DOOR}#{SECRET}&x=\"'"), "en").is_none());
        for server in ["http://echo.example", "ftp://echo.example", "https://echo.example/below", "nothing"] {
            assert!(address(server, &format!("{DOOR}#{SECRET}"), "en").is_none(), "{server}: the browser does it");
        }
    }

    #[test]
    fn no_link_leads_anywhere_else() {
        for on in ["/madad/window", "/madad/window/calls/01K/page/check?lang=ur&edit=l1#line-l1", "/madad/window/pages/P1/send"] {
            assert_eq!(to(&format!("https://echo.example{on}")), Leads::On, "{on}");
        }
        assert_eq!(to("https://echo.example/madad/window/closed"), Leads::Closed);
        assert_eq!(to("https://echo.example/madad/window/over"), Leads::Over);
        for out in ["https://wa.me/966500000000?text=hello", "https://api.whatsapp.com/send?phone=1", "https://web.whatsapp.com/"] {
            assert_eq!(to(out), Leads::WhatsApp, "{out}");
        }
        for nowhere in [
            "https://echo.example/", "https://echo.example/app", "https://echo.example/app/settings", "https://echo.example/madad/calls/01K/page/check", "https://echo.example/madad/windows",
            "https://echo.example/madad/window/../../app", "https://echo.example/madad/window/%2e%2e/%2e%2e/app", "https://echo.example/madad/window/calls/../../calls/01K/page",
            "http://echo.example/madad/window", "https://echo.example:8443/madad/window", "https://echo.example.evil.example/madad/window", "https://a:b@echo.example/madad/window",
            "https://evil.example/madad/window/closed", "http://wa.me/1", "https://wa.me.evil.example/1", "https://wa.me@evil.example/1", "https://wa.me:8443/1", "https://x:y@wa.me/1",
            "whatsapp://send?phone=1", "file:///etc/hosts", "data:text/html,x", "javascript:alert(1)", "about:blank", "mailto:a@b.example", "echoledger://x", "tauri://localhost",
        ] {
            assert_eq!(to(nowhere), Leads::Nowhere, "{nowhere}");
        }
    }

    #[test]
    fn only_the_page_itself_can_be_saved() {
        let saves = |path: &str| is_file(&own(), &Url::parse(path).unwrap());
        assert!(saves("https://echo.example/madad/window/pages/P1/file/pdf?lang=en") && saves("https://echo.example/madad/window/pages/P1/file/word"));
        for other in ["https://echo.example/madad/window/calls/01K/page/sound", "https://echo.example/madad/window/pages/P1/file/exe", "https://echo.example/madad/pages/P1/file/pdf", "https://evil.example/madad/window/pages/P1/file/pdf"] {
            assert!(!saves(other), "{other}");
        }
    }

    #[test]
    fn what_proves_the_window_goes_to_its_door_and_the_server_gets_only_the_hash() {
        let ((one, one_hash), (two, _)) = (proof().unwrap(), proof().unwrap());
        assert!(one != two && one.len() == 43 && one_hash.len() == 64 && one_hash == hash(&one));
        assert_eq!(hash("proof"), "c1cda26362828b69266512052b97cb3729e3b052e4ade47c0a1e3383defe73c7", "as the server works it out");
        let script = hands_over("p-_\"</script>", true);
        assert!(script.starts_with("if (location.pathname === \"/madad/window\") ") && script.contains(r#""proof":"p-_\"</script>""#) && script.contains(r#""how":"pdf""#), "{script}");
        assert!(hands_over("p", false).contains(r#""how":"""#));
    }

    /// One after the other: they share the one note.
    #[tokio::test]
    async fn without_internet_or_with_a_slow_server_there_is_no_address_and_nobody_waits_for_it() {
        let ask = async |answer: AppResult<Value>| address_from(async { answer }, Duration::from_secs(5), "https://echo.example/", "ur").await;
        assert_eq!(ask(Ok(json!({ "page": format!("{DOOR}#{SECRET}"), "seconds": 60 }))).await.unwrap(), own());
        assert!(ask(Err(AppError::msg("no connection"))).await.is_err());
        for wrong in [json!({}), json!({ "page": null }), json!({ "page": "https://evil.example/" }), json!([])] {
            assert!(ask(Ok(wrong)).await.is_err());
        }
        let began = std::time::Instant::now();
        assert!(address_from(std::future::pending(), Duration::from_millis(50), "https://echo.example/", "ur").await.is_err());
        assert!(began.elapsed() < Duration::from_secs(2));
        assert!(ASKS_FOR <= Duration::from_secs(5) && OPENS_WITHIN <= Duration::from_secs(10), "then it is the browser's turn");
    }

    #[test]
    fn it_ends_once_and_the_browser_takes_over_only_for_a_window_that_shows_nothing() {
        let at = |path: &str| is_inside(&own(), &Url::parse(&format!("https://echo.example{path}")).unwrap());
        assert!(at("/madad/window/calls/01K/page/check") && !at("/madad/window") && !at("/madad/window/over") && !at("/app"));

        let first = wants();
        assert!(opens(first, "01K", "ur", true) && is_open(first));
        let slow = ends(first, true).expect("nothing came within the time");
        assert_eq!((slow.session.as_str(), slow.lang.as_str(), slow.copy), ("01K", "ur", true), "the browser opens the same");
        assert!(ends(first, true).is_none() && ends(first, false).is_none(), "once");

        let second = wants();
        assert!(opens(second, "01K", "en", false));
        came_in(second);
        assert!(ends(second, true).is_none(), "a page that is there stays, however long it takes");
        assert!(ends(first, false).is_none(), "an older window says nothing about this one");
        assert!(ends(second, false).is_some(), "but it can be over, or closed");
        came_in(second);
        assert!(open_now().1.is_none());

        // Locked, or another account, at any moment on its way: no window, and no browser for the account before.
        let asked = wants();
        all_end();
        assert!(!opens(asked, "01K", "en", false), "while the server answered");
        let built = wants();
        assert!(opens(built, "01K", "en", false));
        all_end();
        assert!(!is_open(built) && ends(built, true).is_none() && ends(built, false).is_none(), "while the window was built");
        assert_ne!(open_now().0, built, "open() says so, and no browser opens");
    }

    #[test]
    fn it_is_trusted_with_nothing_and_its_address_is_written_nowhere() {
        let source = include_str!("page_window.rs").split("#[cfg(test)]").next().unwrap();
        for has in [".incognito(true)", "NewWindowResponse::Deny", "crate::privacy::window(app, builder, PAGE"] {
            assert!(source.contains(has), "{has}");
        }
        for log in ["diag::", "println!", "eprintln!", "log::", "dbg!", "tracing::"] {
            assert!(!source.contains(log), "{log}");
        }
        // However slow or broken the page is, the recording and the question about it are somewhere else.
        for never in ["actions::", ".capture", "stop_recording", "pause_recording", "after_call", "crate::audio"] {
            assert!(!source.lines().filter(|line| !line.trim_start().starts_with("//")).any(|line| line.contains(never)), "{never}");
        }
        for file in std::fs::read_dir(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("capabilities")).unwrap() {
            let capability: Value = serde_json::from_str(&std::fs::read_to_string(file.unwrap().path()).unwrap()).unwrap();
            assert!(capability["remote"].is_null(), "no page of a server may ask the app for anything");
            assert!(!capability["windows"].as_array().unwrap().iter().any(|label| label.as_str().unwrap().contains(['*', '?']) && label != "recording-*" || label == PAGE), "{capability}");
        }
    }

    #[test]
    fn it_goes_when_echoledger_locks_or_another_account_comes_and_stands_back_when_a_call_starts() {
        let commands = include_str!("../commands.rs");
        assert_eq!(commands.matches("crate::recording_window::close_all(").count(), 3);
        for (after, _) in commands.match_indices("crate::recording_window::close_all(") {
            assert!(commands[after..].lines().nth(1).unwrap().contains("crate::madad::page_window::close("), "beside the recordings' own windows");
        }
        let call = include_str!("../overlay/call/mod.rs");
        assert!(call.contains("crate::privacy::call_window_private_again(&starts);\n                crate::madad::page_window::call_starts(&starts);"));
        // One that began before the window was there: it is not built in front, and looked at once more when it stands.
        let own = include_str!("page_window.rs").split("#[cfg(test)]").next().unwrap();
        let (built, looks, watch) = (own.find("!built ||").unwrap(), own.find("if call::runs() {\n        call_starts(app);").unwrap(), own.find("sleep(OPENS_WITHIN)").unwrap());
        assert!(built < looks && looks < watch && own.contains(".always_on_top(!is_call)"));
        assert!(own.contains("matches!(event, WindowEvent::Destroyed) {\n            ends(number, false);"), "closed by hand, it does not come back in the browser");
    }
}
