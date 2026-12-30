//! Each window may call only the app commands its capability grants (permissions/windows.toml, capabilities/*.json),
//! and each grant is exactly what that window's code calls: its view and everything the view imports, statically or
//! not, plus what main.tsx imports at start-up (it runs in every window), through src/lib/ipc.ts (its `api` object and
//! the helpers it exports, such as subscribeCaptions).
//! A command the code starts to call fails here until its window's list has it; one it stops calling, until it is
//! taken off. So a window that shows one small thing can never call delete_session, export_transcript,
//! transcription_key_set or pair_device.

use std::collections::{BTreeMap, BTreeSet};
use std::path::{Path, PathBuf};
use std::sync::LazyLock;

use regex::Regex;
use serde_json::Value;

fn root() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR"))
}

fn read(path: &Path) -> String {
    std::fs::read_to_string(path).unwrap_or_else(|e| panic!("{}: {e}", path.display()))
}

/// The window permissions: identifier → the commands it allows.
fn granted() -> BTreeMap<String, BTreeSet<String>> {
    let text = read(&root().join("permissions/windows.toml"));
    let identifier = Regex::new(r#"identifier = "([^"]+)""#).unwrap();
    let name = Regex::new(r#""([a-z0-9_]+)""#).unwrap();
    let mut permissions = BTreeMap::new();
    for block in text.split("[[permission]]").skip(1) {
        let id = identifier.captures(block).expect("an identifier")[1].to_owned();
        let list = &block[block.find("commands.allow = [").expect("commands.allow")..];
        let list = &list[..list.find(']').expect("the list ends")];
        let commands: BTreeSet<String> = name.captures_iter(list).map(|c| c[1].to_owned()).collect();
        assert!(permissions.insert(id.clone(), commands).is_none(), "{id} twice");
    }
    permissions
}

/// The commands the core registers (`generate_handler!` in lib.rs).
fn registered() -> BTreeSet<String> {
    let lib = read(&root().join("src/lib.rs"));
    let list = &lib[lib.find("generate_handler![").expect("the handler list")..];
    let list = &list[..list.find("]))").expect("its end")];
    let line = Regex::new(r"^\s*(?:[a-z_0-9]+::)+([a-z_0-9]+),\s*$").unwrap();
    list.lines().skip(1).filter(|l| !l.trim().is_empty()).map(|l| line.captures(l).unwrap_or_else(|| panic!("not a command: {l}"))[1].to_owned()).collect()
}

/// How the front end reaches commands: `api.<property>` and the helpers ipc.ts exports outside the `api` object (such
/// as subscribeCaptions), each with the commands it invokes.
struct Front {
    api: BTreeMap<String, BTreeSet<String>>,
    helpers: Vec<(Regex, BTreeSet<String>)>,
}

/// One call of a command, with or without the kind of its answer: `invoke("x"`, `invoke<Y>("x"` and a kind that has
/// kinds of its own, `invoke<Record<string, unknown>>("x"`. `each_call_in_ipc_ts_is_read` watches that it misses none.
static INVOKE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r#"\binvoke(?:<.*?>)?\(\s*"([a-z_0-9]+)""#).unwrap());
static API_USE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\bapi\s*\.\s*([A-Za-z_$][\w$]*)").unwrap());
static FROM: LazyLock<Regex> = LazyLock::new(|| Regex::new(r#"(?:import|export)\s[^"';]*?from\s*["']([^"']+)["']"#).unwrap());
static BARE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r#"(?m)^\s*import\s*["']([^"']+)["']"#).unwrap());
static DYNAMIC: LazyLock<Regex> = LazyLock::new(|| Regex::new(r#"import\(\s*["']([^"']+)["']\s*\)"#).unwrap());

fn front(src: &Path) -> Front {
    let ipc = read(&src.join("lib/ipc.ts"));
    let start = ipc.find("export const api = {").expect("the api object");
    let end = start + ipc[start..].find("\n};\n").expect("its end");
    let property = Regex::new(r"^  (?:async )?([A-Za-z_$][\w$]*)\s*[:(]").unwrap();
    let mut api: BTreeMap<String, BTreeSet<String>> = BTreeMap::new();
    let mut current = None;
    for line in ipc[start..end].lines().skip(1) {
        if let Some(c) = property.captures(line) {
            current = Some(c[1].to_owned());
        }
        if let Some(name) = &current {
            api.entry(name.clone()).or_default().extend(INVOKE.captures_iter(line).map(|c| c[1].to_owned()));
        }
    }
    let mut helpers = Vec::new();
    let outside = format!("{}{}", &ipc[..start], &ipc[end..]);
    let mut rest = outside.clone();
    let function = Regex::new(r"(?m)^export (?:async )?function ([A-Za-z_$][\w$]*)").unwrap();
    for c in function.captures_iter(&outside) {
        let body = &outside[c.get(0).unwrap().start()..];
        let body = &body[..body.find("\n}\n").expect("the function ends")];
        let commands: BTreeSet<String> = INVOKE.captures_iter(body).map(|i| i[1].to_owned()).collect();
        if !commands.is_empty() {
            helpers.push((Regex::new(&format!(r"(function\s+)?\b{}\s*\(", regex::escape(&c[1]))).unwrap(), commands));
            rest = rest.replacen(body, "", 1);
        }
    }
    let stray: Vec<_> = INVOKE.captures_iter(&rest).map(|c| c[1].to_owned()).collect();
    assert!(stray.is_empty(), "ipc.ts invokes {stray:?} outside the api object and its exported functions");
    Front { api, helpers }
}

/// The commands one file's code calls.
fn calls_in(file: &Path, front: &Front) -> BTreeSet<String> {
    let text = read(file);
    let mut commands = BTreeSet::new();
    for name in API_USE.captures_iter(&text) {
        let invoked = front.api.get(&name[1]).unwrap_or_else(|| panic!("{}: api.{} is not in the api object", file.display(), &name[1]));
        commands.extend(invoked.iter().cloned());
    }
    for (used, invoked) in &front.helpers {
        if used.captures_iter(&text).any(|c| c.get(1).is_none()) {
            commands.extend(invoked.iter().cloned());
        }
    }
    commands
}

/// A file's imports that are this app's own files: static, re-exported and dynamic (`import("…")`) alike.
fn imports(file: &Path, dynamic: bool) -> Vec<PathBuf> {
    let text = read(file);
    let mut specs: Vec<String> = FROM.captures_iter(&text).chain(BARE.captures_iter(&text)).map(|c| c[1].to_owned()).collect();
    if dynamic {
        specs.extend(DYNAMIC.captures_iter(&text).map(|c| c[1].to_owned()));
    }
    let dir = file.parent().unwrap();
    specs
        .into_iter()
        .filter(|spec| spec.starts_with('.'))
        .filter_map(|spec| {
            ["", ".ts", ".tsx", ".js", ".mjs", "/index.ts", "/index.tsx"].iter().map(|ext| under(dir, &format!("{spec}{ext}"))).find(|p| p.is_file())
        })
        .filter(|p| !p.to_string_lossy().contains(".test.") && !p.components().any(|c| c.as_os_str() == "test"))
        .collect()
}

/// `dir` joined with a relative import path, `.` and `..` resolved (canonicalize would give Windows a verbatim path).
fn under(dir: &Path, relative: &str) -> PathBuf {
    let mut path = dir.to_path_buf();
    for part in relative.split('/') {
        match part {
            "" | "." => {}
            ".." => {
                path.pop();
            }
            name => path.push(name),
        }
    }
    path
}

fn reachable(roots: Vec<PathBuf>, files: &mut BTreeSet<PathBuf>) {
    let mut stack = roots;
    while let Some(file) = stack.pop() {
        if files.insert(file.clone()) {
            stack.extend(imports(&file, true));
        }
    }
}

/// What each window's code calls, by window permission.
fn called() -> BTreeMap<String, BTreeSet<String>> {
    let src = under(&root(), "../src");
    let front = front(&src);
    let main = under(&src, "main.tsx");
    let mut start_up = BTreeSet::from([main.clone()]);
    reachable(imports(&main, false), &mut start_up);
    let views = [
        ("window-main", "views/main/MainApp.tsx"),
        ("window-overlay", "views/overlay/OverlayApp.tsx"),
        ("window-dictation", "views/dictation/DictationApp.tsx"),
        ("window-pill", "views/pill/PillApp.tsx"),
        ("window-review", "views/review/ReviewApp.tsx"),
        ("window-mic-prompt", "views/micprompt/MicPromptApp.tsx"),
        ("window-translate", "views/translate/TranslateOverlayApp.tsx"),
        ("window-share-check", "views/sharecheck/ShareCheckWindow.tsx"),
        ("window-assist", "v2/assist/AssistApp.tsx"),
        ("window-recording", "views/recording/RecordingWindowApp.tsx"),
        ("window-call", "views/call/CallApp.tsx"),
        ("window-call-bar", "views/call/CallBar.tsx"),
    ];
    let main_text = read(&main);
    for (_, view) in &views {
        assert!(main_text.contains(&format!("import(\"./{}\")", view.trim_end_matches(".tsx"))), "main.tsx no longer loads {view}");
    }
    let mut seen: BTreeMap<PathBuf, BTreeSet<String>> = BTreeMap::new();
    views
        .into_iter()
        .map(|(permission, view)| {
            let mut files = start_up.clone();
            reachable(vec![under(&src, view)], &mut files);
            let commands = files.iter().flat_map(|file| seen.entry(file.clone()).or_insert_with(|| calls_in(file, &front)).clone()).collect();
            (permission.to_owned(), commands)
        })
        .collect()
}

/// A call that INVOKE cannot read would leave its command out of every window's list, and the app would refuse it only
/// when somebody uses it. So each line of ipc.ts that calls invoke gives as many names as it has calls.
#[test]
fn each_call_in_ipc_ts_is_read() {
    let ipc = read(&root().join("../src/lib/ipc.ts"));
    let call = Regex::new(r"\binvoke\s*[<(]").unwrap();
    let unread: Vec<_> = ipc
        .lines()
        .enumerate()
        .filter(|(_, line)| !line.trim_start().starts_with("//") && !line.trim_start().starts_with('*'))
        .filter(|(_, line)| call.find_iter(line).count() != INVOKE.captures_iter(line).count())
        .map(|(n, line)| format!("line {}: {}", n + 1, line.trim()))
        .collect();
    assert!(unread.is_empty(), "write the command's name on the line of its invoke:\n{}", unread.join("\n"));
    for (written, name) in [
        (r#"invoke("app_status")"#, "app_status"),
        (r#"invoke<void>("pill_moved")"#, "pill_moved"),
        (r#"invoke<Record<string, unknown>>("session_detail", { id })"#, "session_detail"),
        (r#"invoke<Answer<{ data: View[]; version: number }>>("views_order", { ids })"#, "views_order"),
        (r#"invoke<(a: string) => void>("odd_one")"#, "odd_one"),
    ] {
        assert_eq!(INVOKE.captures_iter(written).map(|c| c[1].to_owned()).collect::<Vec<_>>(), [name], "{written}");
    }
}

#[test]
fn each_window_is_granted_exactly_the_commands_its_code_calls() {
    let granted = granted();
    let called = called();
    assert_eq!(granted.keys().collect::<Vec<_>>(), called.keys().collect::<Vec<_>>(), "one permission per window view");
    let mut wrong = Vec::new();
    for (permission, calls) in &called {
        let grants = &granted[permission];
        let missing: Vec<_> = calls.difference(grants).collect();
        let unused: Vec<_> = grants.difference(calls).collect();
        if !missing.is_empty() {
            wrong.push(format!("{permission}: add {missing:?} to permissions/windows.toml"));
        }
        if !unused.is_empty() {
            wrong.push(format!("{permission}: take {unused:?} off permissions/windows.toml (its code no longer calls them)"));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

#[test]
fn only_registered_commands_are_granted_and_the_dangerous_ones_only_to_the_main_window() {
    let registered = registered();
    assert!(registered.len() > 300, "{}", registered.len());
    for (permission, commands) in granted() {
        let unknown: Vec<_> = commands.difference(&registered).collect();
        assert!(unknown.is_empty(), "{permission} grants commands the core doesn't have: {unknown:?}");
        for command in ["delete_session", "export_transcript", "transcription_key_set", "pair_device", "account_delete"] {
            // Each by name, the windows that may call it. export_transcript: also a recording's own window, whose page's
            // Export it is (the main window's kind, recording_window.rs); the page sends an id and a format, and the
            // file goes where the save dialog says, as sessions_export and save_audio do.
            let may: &[&str] = if command == "export_transcript" { &["window-main", "window-recording"] } else { &["window-main"] };
            if !may.contains(&permission.as_str()) {
                assert!(!commands.contains(command), "{permission} may call {command}");
            }
        }
    }
}

/// While the app lock is on, a recording's details and names and the Library's own views are neither read nor changed.
#[test]
fn a_recordings_details_and_names_and_the_librarys_views_wait_for_the_lock() {
    let commands = read(&root().join("src/commands.rs"));
    for name in ["session_detail", "speakers_rename", "view_create", "view_update", "view_delete", "views_order"] {
        let start = commands.find(&format!("pub async fn {name}(")).unwrap_or_else(|| panic!("{name}"));
        let body = &commands[start..];
        let body = &body[..body.find("\n}\n").unwrap()];
        let lock = body.find("ensure_unlocked(&").unwrap_or_else(|| panic!("{name} looks at the lock"));
        assert!(lock < body.find(".await").unwrap(), "{name} looks at the lock first");
    }
}

#[test]
fn every_window_has_one_capability_and_it_names_that_windows_commands() {
    let mut holders: BTreeMap<String, Vec<String>> = BTreeMap::new();
    for entry in std::fs::read_dir(root().join("capabilities")).unwrap() {
        let path = entry.unwrap().path();
        let capability: Value = serde_json::from_str(&read(&path)).unwrap();
        let windows: Vec<&str> = capability["windows"].as_array().unwrap().iter().map(|w| w.as_str().unwrap()).collect();
        let own: Vec<&str> = capability["permissions"].as_array().unwrap().iter().filter_map(|p| p.as_str()).filter(|p| p.starts_with("window-")).collect();
        assert_eq!(own.len(), 1, "{}: one window permission", path.display());
        for window in windows {
            holders.entry(window.to_owned()).or_default().push(own[0].to_owned());
        }
    }
    // A recording's own windows (recording-<id>, built as they open) share one capability, by their pattern.
    assert_eq!(holders.remove("recording-*"), Some(vec!["window-recording".to_owned()]), "{holders:?}");
    for (label, kind) in desktop_lib::privacy::KNOWN {
        // The page after a call comes from the server: no command of the app answers it.
        if kind == desktop_lib::privacy::Kind::Page {
            assert_eq!(holders.get(label), None, "{label}");
            continue;
        }
        let expected = if label.starts_with("share-check-") { "window-share-check".to_owned() } else { format!("window-{label}") };
        assert_eq!(holders.get(label), Some(&vec![expected]), "{label}");
    }
    assert_eq!(holders.len(), desktop_lib::privacy::KNOWN.len() - 1, "every window but that one: {holders:?}");
}
