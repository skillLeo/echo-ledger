//! The core's own words in the window's language (D-252): the menu bar icon's menu, the Dock's, Windows' Jump List and
//! the notifications the core sends are written here in English, and the window, whenever its language changes, sends
//! their lines in its language (src/i18n/coreWords.json lists the English lines, each put through the window's
//! catalogue). They are kept (`core_words.json`), so the next start speaks the language before the window has loaded.
//! An English window sends none; a line without one stays English. A line with values (":time", ":count") is filled in
//! here, each value isolated in a right-to-left language, as the window's t() does.

use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::sync::RwLock;
use std::sync::atomic::{AtomicBool, Ordering};

use serde::{Deserialize, Serialize};

/// The English lines the core says in the window's language: the same file the window reads.
pub const KNOWN: &str = include_str!("../../src/i18n/coreWords.json");

/// The longest line taken (a sentence of the tray is far shorter).
const LONGEST: usize = 400;

/// The window's language and its lines for the core's English ones.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct Words {
    pub language: String,
    pub lines: HashMap<String, String>,
}

static WORDS: RwLock<Option<Words>> = RwLock::new(None);

/// The English lines the window may send lines for.
pub fn known() -> Vec<String> {
    serde_json::from_str(KNOWN).unwrap_or_default()
}

/// What the window sent, as kept (pure): a language code of two or three letters (anything else, and English, none);
/// only the known lines, each trimmed, not empty, not too long, with exactly its English line's placeholders, and no
/// control character or bidi embedding, override or isolate of its own (the core isolates values itself).
pub fn accept(language: &str, lines: HashMap<String, String>) -> Words {
    let language = language.trim().to_ascii_lowercase();
    let code = (2..=3).contains(&language.len()) && language.bytes().all(|b| b.is_ascii_lowercase());
    if !code || language == "en" {
        return Words { language: "en".into(), lines: HashMap::new() };
    }
    let known = known();
    let lines = lines
        .into_iter()
        .filter(|(english, _)| known.iter().any(|k| k == english))
        .filter_map(|(english, line)| {
            let line = line.trim().to_string();
            let fits = !line.is_empty() && line.chars().count() <= LONGEST && line.chars().all(allowed) && placeholders(&line) == placeholders(&english);
            fits.then_some((english, line))
        })
        .collect();
    Words { language, lines }
}

/// A character a line may hold: no control character, and none of the bidi embeddings, overrides or isolates
/// (U+202A–U+202E, U+2066–U+2069) that would turn the menu's text around.
fn allowed(c: char) -> bool {
    !c.is_control() && !matches!(c, '\u{202A}'..='\u{202E}' | '\u{2066}'..='\u{2069}')
}

/// A line's placeholders (":time", ":count"), as a set.
fn placeholders(line: &str) -> std::collections::BTreeSet<String> {
    let mut found = std::collections::BTreeSet::new();
    let mut rest = line;
    while let Some(at) = rest.find(':') {
        let name: String = rest[at + 1..].chars().take_while(|c| c.is_ascii_alphanumeric() || *c == '_').collect();
        if !name.is_empty() {
            found.insert(name.clone());
        }
        rest = &rest[at + 1 + name.len()..];
    }
    found
}

/// Whether `language` is written right to left.
fn rtl(language: &str) -> bool {
    matches!(language, "ur" | "ar" | "fa" | "he")
}

/// `english` in `words` (pure): its line, or the English.
pub fn tr_in(words: &Words, english: &str) -> String {
    words.lines.get(english).cloned().unwrap_or_else(|| english.to_string())
}

/// `english` in `words` with its values in place (pure): `:name` for each (name, value), the longest names first so
/// `:count` never eats `:counted`; in a right-to-left language each value is isolated (FSI … PDI), so a Latin name or a
/// time keeps its own order inside the sentence.
pub fn tr_with_in(words: &Words, english: &str, values: &[(&str, &str)]) -> String {
    fill_in(words, tr_in(words, english), values)
}

/// `line` with its values in place, as [`tr_with_in`] puts them (pure).
fn fill_in(words: &Words, mut line: String, values: &[(&str, &str)]) -> String {
    let mut values: Vec<&(&str, &str)> = values.iter().collect();
    values.sort_by_key(|(name, _)| std::cmp::Reverse(name.len()));
    let isolate = rtl(&words.language);
    for (name, value) in values {
        let value = if isolate { format!("\u{2068}{value}\u{2069}") } else { (*value).to_string() };
        line = line.replace(&format!(":{name}"), &value);
    }
    line
}

/// A line's form for `count` (pure), as the window's tc() picks it for English and Urdu (Laravel's trans_choice, its
/// forms without conditions): "one|other", the first for 1, the second for any other number; a line of one form is
/// that form.
pub fn form_for(line: &str, count: usize) -> &str {
    let mut forms = line.split('|');
    let one = forms.next().unwrap_or(line);
    match forms.next() {
        Some(other) if count != 1 => other,
        _ => one,
    }
}

/// `english` for `count` in `words` (pure): its form for the number, then `:count` in place as [`tr_with_in`] puts it.
pub fn tr_count_in(words: &Words, english: &str, count: usize) -> String {
    let line = tr_in(words, english);
    fill_in(words, form_for(&line, count).to_string(), &[("count", &count.to_string())])
}

/// `english` for `count` in the window's language now (the window's tc()).
pub fn tr_count(english: &str, count: usize) -> String {
    match WORDS.read().unwrap_or_else(|p| p.into_inner()).as_ref() {
        Some(words) => tr_count_in(words, english, count),
        None => tr_count_in(&Words::default(), english, count),
    }
}

/// `english` for `count` in `words` with more values than `:count` (pure): its form for the number, then each value
/// in place as [`tr_with_in`] puts it.
pub fn tr_count_with_in(words: &Words, english: &str, count: usize, values: &[(&str, &str)]) -> String {
    let line = tr_in(words, english);
    let count_text = count.to_string();
    let mut all: Vec<(&str, &str)> = vec![("count", count_text.as_str())];
    all.extend_from_slice(values);
    fill_in(words, form_for(&line, count).to_string(), &all)
}

/// `english` for `count` in the window's language now, with its other values in place.
pub fn tr_count_with(english: &str, count: usize, values: &[(&str, &str)]) -> String {
    match WORDS.read().unwrap_or_else(|p| p.into_inner()).as_ref() {
        Some(words) => tr_count_with_in(words, english, count, values),
        None => tr_count_with_in(&Words::default(), english, count, values),
    }
}

/// `english` in the window's language now.
pub fn tr(english: &str) -> String {
    match WORDS.read().unwrap_or_else(|p| p.into_inner()).as_ref() {
        Some(words) => tr_in(words, english),
        None => english.to_string(),
    }
}

/// `english` in the window's language now, with its values in place.
pub fn tr_with(english: &str, values: &[(&str, &str)]) -> String {
    match WORDS.read().unwrap_or_else(|p| p.into_inner()).as_ref() {
        Some(words) => tr_with_in(words, english, values),
        None => tr_with_in(&Words::default(), english, values),
    }
}

/// Whether the assistant goes by its new name, "Call Assistant": the `ca_names` flag of the server's config last taken
/// (`AppState::apply_config`; off until one says it).
static NEW_NAMES: std::sync::LazyLock<AtomicBool> = std::sync::LazyLock::new(|| AtomicBool::new(crate::ui_flags::ca_flags_on_in_tests()));

/// The server's config said whether `ca_names` is on (`AppState::apply_config`).
pub fn follow_names(on: bool) {
    NEW_NAMES.store(on, Ordering::Relaxed);
}

/// Whether the assistant goes by its new name now (the `ca_names` flag last taken).
pub fn new_names() -> bool {
    NEW_NAMES.load(Ordering::Relaxed)
}

/// A line the core says with the assistant's name (V23-34), written with its new name ("Call Assistant", "the
/// assistant card"), in the name the person has now: "Live Assist" while `ca_names` is off (`assist::stop::named`). Put
/// it through tr() after, as `tr(&named(…))`: the window sends the Urdu of both. The old lines go when ca_names is on
/// for everyone.
pub fn named(line: &str) -> String {
    crate::assist::stop::named(line, new_names())
}

/// Tests: a line pinned with the old name ("Live Assist", as an ordinary run says it) as the core says it now, the new
/// name with every Call Assistant flag on (`ECHOLEDGER_TEST_CA_FLAGS_ON=1`, ui_flags::ca_flags_on_in_tests).
#[cfg(test)]
pub fn old_name_now(line: &str) -> String {
    if new_names() { line.replace("Live Assist", "Call Assistant") } else { line.to_string() }
}

/// The words spoken now (none before the window sent any: the core's English).
pub fn now() -> Words {
    WORDS.read().unwrap_or_else(|p| p.into_inner()).clone().unwrap_or_default()
}

/// Whether the window's language now reads right to left (the floating windows' stack goes beside the pill on its left
/// first, `overlay::stack`).
pub fn reads_right_to_left() -> bool {
    rtl(&language())
}

/// The window's language now ("en" before any was sent).
pub fn language() -> String {
    WORDS.read().unwrap_or_else(|p| p.into_inner()).as_ref().map_or_else(|| "en".to_string(), |w| w.language.clone())
}

/// Takes `words` as the ones spoken now; whether they changed.
pub fn set(words: Words) -> bool {
    let mut now = WORDS.write().unwrap_or_else(|p| p.into_inner());
    if now.as_ref() == Some(&words) {
        return false;
    }
    *now = Some(words);
    true
}

pub fn path(data_dir: &Path) -> PathBuf {
    data_dir.join("core_words.json")
}

/// The words kept by the last window (none on a first start, or a file that can't be read).
pub fn load(data_dir: &Path) -> Option<Words> {
    let bytes = std::fs::read(path(data_dir)).ok()?;
    let kept: Words = serde_json::from_slice(&bytes).ok()?;
    // Read again through the same rules, so a file from another build never brings in more than this one takes.
    Some(accept(&kept.language, kept.lines))
}

pub fn save(data_dir: &Path, words: &Words) -> std::io::Result<()> {
    let file = path(data_dir);
    let tmp = file.with_extension("json.tmp");
    std::fs::write(&tmp, serde_json::to_vec_pretty(words)?)?;
    std::fs::rename(tmp, file)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn urdu(pairs: &[(&str, &str)]) -> Words {
        accept("ur", pairs.iter().map(|(k, v)| (k.to_string(), v.to_string())).collect())
    }

    #[test]
    fn the_known_lines_are_a_list_of_english_lines_once_each() {
        let known = known();
        assert!(known.len() > 30, "the tray, the Dock, the Jump List and the notifications");
        let mut seen = std::collections::HashSet::new();
        for line in &known {
            assert!(!line.trim().is_empty() && line.trim() == line, "{line:?}");
            assert!(seen.insert(line), "{line} twice");
        }
    }

    #[test]
    fn only_known_lines_are_taken_and_english_takes_none() {
        let words = urdu(&[("Open EchoLedger", " EchoLedger کھولیں "), ("Not a line of ours", "x"), ("Quit EchoLedger", "  ")]);
        assert_eq!(words.language, "ur");
        assert_eq!(words.lines.len(), 1, "unknown lines and empty ones are dropped");
        assert_eq!(tr_in(&words, "Open EchoLedger"), "EchoLedger کھولیں", "trimmed");
        assert_eq!(tr_in(&words, "Quit EchoLedger"), "Quit EchoLedger", "none: English");
        let english = accept("EN", HashMap::from([("Open EchoLedger".to_string(), "x".to_string())]));
        assert_eq!(english, Words { language: "en".into(), lines: HashMap::new() });
        let long = accept("ur", HashMap::from([("Open EchoLedger".to_string(), "x".repeat(LONGEST + 1))]));
        assert!(long.lines.is_empty());
    }

    #[test]
    fn a_line_with_other_placeholders_or_hidden_controls_and_a_language_that_is_no_code_are_refused() {
        // Its English line's placeholders, no more and no fewer.
        let words = urdu(&[("Recording · :time", "ریکارڈنگ · :time"), ("Paused · :time", "رکی ہوئی"), ("Open EchoLedger", "EchoLedger :name کھولیں")]);
        assert_eq!(words.lines.keys().collect::<Vec<_>>(), ["Recording · :time"]);
        assert_eq!(urdu(&[("Review Recordings (:count)", "(:count) ریکارڈنگز دیکھیں")]).lines.len(), 1, "a placeholder may move");
        // No control character, and no embedding, override or isolate of the line's own.
        for bad in ["EchoLedger\nکھولیں", "EchoLedger\u{0007}کھولیں", "\u{202E}EchoLedger کھولیں", "\u{202A}EchoLedger کھولیں", "EchoLedger\u{2066} کھولیں", "\u{2069}EchoLedger کھولیں"] {
            assert!(urdu(&[("Open EchoLedger", bad)]).lines.is_empty(), "{bad:?}");
        }
        assert_eq!(urdu(&[("Open EchoLedger", "EchoLedger کھولیں")]).lines.len(), 1);
        // A language is two or three lower-case letters; anything else is taken as English, with no lines.
        let line = || HashMap::from([("Open EchoLedger".to_string(), "EchoLedger کھولیں".to_string())]);
        for bad in ["u", "urdu", "u1", "ur-PK", "ür", "", "../x"] {
            assert_eq!(accept(bad, line()), Words { language: "en".into(), lines: HashMap::new() }, "{bad:?}");
        }
        assert_eq!(accept("UR", line()).language, "ur");
        assert_eq!(accept("fil", line()).language, "fil");
    }

    #[test]
    fn a_count_with_more_values_picks_its_form_and_isolates_each_value_in_urdu() {
        let line = ":count recording has waited :days days on this computer. Free up space to upload it.|:count recordings have waited :days days on this computer. Free up space to upload them.";
        let english = Words::default();
        assert_eq!(tr_count_with_in(&english, line, 1, &[("days", "5")]), "1 recording has waited 5 days on this computer. Free up space to upload it.");
        assert_eq!(tr_count_with_in(&english, line, 2, &[("days", "7")]), "2 recordings have waited 7 days on this computer. Free up space to upload them.");
        let words = urdu(&[(line, ":count ریکارڈنگ :days دن سے انتظار میں ہے۔|:count ریکارڈنگز :days دن سے انتظار میں ہیں۔")]);
        assert_eq!(tr_count_with_in(&words, line, 2, &[("days", "7")]), "\u{2068}2\u{2069} ریکارڈنگز \u{2068}7\u{2069} دن سے انتظار میں ہیں۔");
    }

    #[test]
    fn every_urdu_line_the_window_has_for_them_is_taken() {
        // The catalogue's lines (src/i18n/ur.json) pass the rules above: none is dropped on its way to the core.
        let catalogue: HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        let known = known();
        let sent: HashMap<String, String> = known.iter().map(|line| (line.clone(), catalogue.get(line).cloned().unwrap_or_default())).collect();
        let taken = accept("ur", sent);
        let dropped: Vec<&String> = known.iter().filter(|line| !taken.lines.contains_key(*line)).collect();
        assert!(dropped.is_empty(), "dropped: {dropped:?}");
    }

    #[test]
    fn values_go_in_place_isolated_right_to_left() {
        let words = urdu(&[("Recording · :time", "ریکارڈنگ · :time")]);
        assert_eq!(tr_with_in(&words, "Recording · :time", &[("time", "12:04")]), "ریکارڈنگ · \u{2068}12:04\u{2069}");
        assert_eq!(tr_with_in(&Words::default(), "Recording · :time", &[("time", "12:04")]), "Recording · 12:04", "English: as written");
        // The longest name first: :count never takes the start of :counted.
        let both = Words { language: "en".into(), lines: HashMap::new() };
        assert_eq!(tr_with_in(&both, ":count of :counted", &[("count", "1"), ("counted", "2")]), "1 of 2");
    }

    #[test]
    fn a_count_takes_its_form_as_the_window_s_tc_does() {
        let words = urdu(&[(":count calls", ":count کال|:count کالز")]);
        assert_eq!(tr_count_in(&words, ":count calls", 2), "\u{2068}2\u{2069} کالز");
        assert_eq!(tr_count_in(&words, ":count calls", 1), "\u{2068}1\u{2069} کال");
        assert_eq!(tr_count_in(&Words::default(), ":count calls", 3), "3 calls", "English: the key, one form");
        assert_eq!(form_for("one|other", 0), "other");
        assert_eq!(form_for("only", 5), "only");
    }

    #[test]
    fn what_was_kept_comes_back_through_the_same_rules() {
        let dir = tempfile::tempdir().unwrap();
        assert_eq!(load(dir.path()), None);
        let words = urdu(&[("Open EchoLedger", "EchoLedger کھولیں")]);
        save(dir.path(), &words).unwrap();
        assert_eq!(load(dir.path()), Some(words.clone()));
        let mut more = words.clone();
        more.lines.insert("Not a line of ours".into(), "x".into());
        save(dir.path(), &more).unwrap();
        assert_eq!(load(dir.path()), Some(words), "a line this build doesn't know is never brought in");
    }

    #[test]
    fn a_line_with_the_assistant_s_name_follows_ca_names_and_the_config_says_it() {
        // Off until a config says it (and never turned on in tests: they run side by side in one process), but with every
        // Call Assistant flag on from the start (ECHOLEDGER_TEST_CA_FLAGS_ON=1).
        assert_eq!(new_names(), crate::ui_flags::ca_flags_on_in_tests());
        assert_eq!(named("Call Assistant is starting."), old_name_now("Live Assist is starting."));
        assert_eq!(named("The Call Assistant card couldn't be hidden from screen shares, so it stays off."), old_name_now("The Live Assist card couldn't be hidden from screen shares, so it stays off."));
        assert_eq!(named("Recording · :time"), "Recording · :time", "a line without the name is left alone");
        assert_eq!(crate::assist::stop::named("Call Assistant is starting.", true), "Call Assistant is starting.", "on: as written");
        let lib = include_str!("lib.rs");
        let apply = &lib[lib.find("pub fn apply_config(&self, config: ServerConfig, read_for: &ReadFor) {").unwrap()..];
        assert!(apply[..apply.find("\n    }\n").unwrap()].contains("words::follow_names(config.ui().is_on(\"ca_names\"));"), "the flag as the menus read it");
        // And as soon as the account's flags change here (PUT /api/account/ui), before the config is read again.
        let commands = include_str!("commands.rs");
        let took = &commands[commands.find("fn took_ui_answer(").unwrap()..];
        assert!(took[..took.find("\n}\n").unwrap()].contains("crate::words::follow_names(config.ui().is_on(\"ca_names\"));"));
    }

    /// The title and the body of every notice `code` says through its own `say(app, NAME, …)`: that puts them through tr() by a
    /// name, where [`every_line_the_core_says_through_tr_is_known`] sees no line. None when one is said that isn't a const of it.
    fn said_by_name(code: &str) -> Option<Vec<String>> {
        let calls = regex::Regex::new(r"[^\w.:]say\(\s*&?app,\s*([^,]+),").unwrap();
        let mut lines = Vec::new();
        for call in calls.captures_iter(code) {
            let written = format!(r#"const {}: \(&str, &str\) = \(\s*"((?:[^"\\]|\\.)*)",\s*"((?:[^"\\]|\\.)*)",?\s*\);"#, regex::escape(call[1].trim()));
            let hit = regex::Regex::new(&written).unwrap().captures(code)?;
            lines.extend([hit[1].replace("\\\"", "\""), hit[2].replace("\\\"", "\"")]);
        }
        Some(lines)
    }

    #[test]
    fn every_notice_said_by_its_name_is_known() {
        let source = include_str!("app_life/goes_on.rs");
        let code = source.split("#[cfg(test)]").next().unwrap();
        assert!(code.contains("tr(title)") && code.contains("tr(body)"), "say() puts both through tr()");
        let lines = said_by_name(code).expect("each notice is a const of that file, so this test can read it");
        assert_eq!(lines.len(), 2 * code.matches(" say(app, ").count(), "every one is seen: {lines:?}");
        assert!(lines.len() >= 6, "{lines:?}");
        let known = known();
        for line in lines {
            assert!(known.contains(&line), "{line:?} is not in src/i18n/coreWords.json");
        }
        // It sees a new one, and one written where it is said.
        let more = "\nconst NEW: (&str, &str) = (\"A \\\"title\\\"\", \"A body\");\nfn f() { say(app, NEW, None) }";
        assert_eq!(said_by_name(more).unwrap(), ["A \"title\"", "A body"]);
        assert_eq!(said_by_name("fn f() { say(app, (\"A title\", \"A body\"), None) }"), None);
    }

    #[test]
    fn every_line_the_core_says_through_tr_is_known() {
        // The English the core puts through tr() and tr_with() is in the list the window translates.
        let known = known();
        let sources = [
            ("tray.rs", include_str!("tray.rs")),
            ("dock.rs", include_str!("dock.rs")),
            ("taskbar.rs", include_str!("taskbar.rs")),
            ("native_menu.rs", include_str!("native_menu.rs")),
            ("account.rs", include_str!("account.rs")),
            ("privacy/mod.rs", include_str!("privacy/mod.rs")),
            ("privacy/share.rs", include_str!("privacy/share.rs")),
            ("after_call_card.rs", include_str!("after_call_card.rs")),
            ("storage.rs", include_str!("storage.rs")),
            ("assist/live.rs", include_str!("assist/live.rs")),
            ("app_feedback.rs", include_str!("app_feedback.rs")),
            ("commands.rs", include_str!("commands.rs")),
        ];
        // tr("…"), tr_with("…", …) and tr_count("…", …), and the tray's w("Mac", "Windows") pairs.
        let called = regex::Regex::new(r#"\btr(?:_with|_count_with|_count)?\("((?:[^"\\]|\\.)*)""#).unwrap();
        // tr(&named("…")) (V23-34): the line with the assistant's new name, and with its old one (`ca_names` off).
        let renamed = regex::Regex::new(r#"\btr(?:_with|_count_with|_count)?\(&(?:crate::words::)?named\("((?:[^"\\]|\\.)*)""#).unwrap();
        let pair = regex::Regex::new(r#"\bw\("((?:[^"\\]|\\.)*)", "((?:[^"\\]|\\.)*)"\)"#).unwrap();
        let mut found = 0;
        for (file, source) in sources {
            let code = source.split("#[cfg(test)]").next().unwrap_or(source);
            let lines = called
                .captures_iter(code)
                .map(|hit| hit[1].to_string())
                .chain(pair.captures_iter(code).flat_map(|hit| [hit[1].to_string(), hit[2].to_string()]))
                .chain(renamed.captures_iter(code).flat_map(|hit| [hit[1].to_string(), crate::assist::stop::named(&hit[1], false)]));
            for line in lines {
                let line = line.replace("\\\"", "\"");
                assert!(known.contains(&line), "{file}: {line:?} is not in src/i18n/coreWords.json");
                found += 1;
            }
        }
        assert!(found > 30, "the core's lines are found ({found})");
        // The lines passed by name or chosen by platform, not written in the call.
        let named = [
            crate::tray::TRANSLATE_LISTENING,
            crate::tray::HIDDEN_WHILE_SHARING,
            crate::native_menu::HIDE_FROM_SHARES_TITLE.0,
            crate::native_menu::HIDE_FROM_SHARES_TITLE.1,
            crate::native_menu::STOP_HIDING.2,
            crate::native_menu::STOP_HIDING.3,
            crate::taskbar::STILL_RUNNING.0,
            crate::taskbar::STILL_RUNNING.1,
            crate::taskbar::STILL_RUNNING_NO_ICON.1,
            crate::taskbar::TRAY_TIP.0,
            crate::taskbar::TRAY_TIP.1,
            crate::call_guard::STOP_FIRST,
            crate::app_life::SAVING_REASON,
            crate::app_life::goes_on::GOES_ON.0,
            crate::app_life::goes_on::GOES_ON.1,
            crate::app_life::goes_on::STOPPED.0,
            crate::app_life::goes_on::STOPPED.1,
            crate::after_call_card::MENU_TITLE,
            crate::overlay::pill_life::NOTE_SAVED,
            crate::overlay::pill_life::RECORDING_SAVED,
            crate::permissions::REFUSALS[0],
            crate::permissions::REFUSALS[1],
            crate::permissions::REFUSALS[2],
            crate::permissions::NOTHING_OPENED,
            crate::permissions::STILL_OPENS,
            crate::permissions::STOPPED_FIRST,
            crate::call_guard::JOINED_LATE.0,
            crate::call_guard::JOINED_LATE.1,
            crate::call_guard::JOINED_LATE.2,
            crate::call_guard::NEVER_JOINED,
            crate::net::uploader::DELETED_THERE,
            crate::net::uploader::NOT_THERE,
            "This recording was deleted on the server, so its upload was stopped.",
            crate::assist::live::PRACTICE_DURING_RECORDING,
            crate::assist::live::PRACTICE_NO_MICROPHONE,
            crate::assist::project::NOT_PUT_BACK,
            crate::assist::project::NOT_REMOVED,
            // Said as tr(&named(…)), in both names.
            crate::assist::live::USED_UP,
            crate::assist::live::STARTING,
            crate::actions::ASSIST_EVERY_CALL_OFF,
            crate::actions::ASSIST_MINUTES_USED,
            crate::detect::TEST_PAGE_NO_ASSISTANT,
            crate::detect::outcome::ALWAYS_NOT_KEPT,
            "Live Assist stays off on test and exam pages.",
            "Live Assist isn't helping on this call. The call is still recording.",
            "This month's Live Assist time is used up.",
            "Live Assist is starting.",
            "Review Recordings (:count)",
            "Review recordings (:count)",
            "Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun",
        ]
        .into_iter()
        .chain(crate::native_menu::HIDE_FROM_SHARES.iter().flat_map(|(_, _, win, mac)| [*win, *mac]))
        .chain(crate::taskbar::JUMP_WORDS);
        for line in named {
            assert!(known.iter().any(|k| k == line), "{line:?} is not in src/i18n/coreWords.json");
        }
    }
}
