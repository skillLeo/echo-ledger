//! The interface flags (contract 2.0.0-a, docs/API.md "Interface flags"): which redesigned screens this person sees,
//! decided by the server and never on the device. `GET /api/config` carries `ui_flags` and `ui_classic`; a flag the
//! app does not know is ignored and one the answer lacks (an older server) is off.
//!
//! The window asks with `ui_flags` (answered from the last config read, no request) and sets "Switch back to classic"
//! with `ui_classic_set` (`PUT /api/account/ui`, which updates the cached config). Both answer
//! `{"ui_flags": {"<name>": bool, …}, "ui_classic": bool, "ui_design": …, "ui_heard": bool}` (desktop/src/v2/flags.ts
//! reads that shape), and `ui:flags` carries it whenever the cached flags change. `ui_heard` is false at start until the
//! first config read has ended ([`heard`]), so a window can wait for the server's flags instead of drawing the classic
//! look it would show with everything off; `ui:flags` says when it turns true, even with no flag changed. A window that read before the first config answer (everything off)
//! takes the first `ui:flags` at once, or when its recording ends; after that it reads them again on its next screen or
//! when a recording ends, never in the middle of one (a window opened in the middle of one reads them once, for its first
//! look). The config is read at start (again within seconds when that read failed, `actions::config_again_soon`), every
//! minute while the app runs (so within a minute of a resume, well inside the contract's 15 minutes) and right after
//! `ui_classic_set`.

use std::collections::BTreeMap;
use std::sync::Mutex;

use serde::Serialize;
use tauri::{AppHandle, Emitter, Manager};

/// The flags this app knows, as the contract names them.
pub const KNOWN: [&str; 44] = [
    "ui_v2.shell",
    "ui_v2.home",
    "ui_v2.library",
    "ui_v2.recording_controls",
    "ui_v2.after_call",
    "ui_v2.live",
    "ui_v2.ask",
    "ui_v2.settings",
    "ui_v2.setup_health",
    "ui_v2.admin",
    "ui_v2.website",
    "live_assist",
    // UX-02 (PLAN_V2_1_POLISH): the panel docked from 1200 px, a flyout below (contract 2.0.0-r).
    "v21_panel_flyout",
    // UX-20 (PLAN_V2_1_POLISH): the main window's own title row on Windows (contract 2.0.0-s, wintitle.rs).
    "v21_win_titlebar",
    // UX-07 (PLAN_V2_1_POLISH): zoom like Chrome in the main window (contract 2.0.0-r).
    "v21_zoom",
    // Desktop Urdu: the window speaks the account's language (src/i18n). Without it here the window never heard it.
    "v21_urdu",
    // Call rules (contract 2.0.0-w and -x): the account's After each call, its rules and its remembered choices.
    "call_rules",
    // PROJECTS_REDESIGN.md (contract 2.0.0-cd): the Projects sidebar, All projects, a project's page and New project.
    "projects_v2",
    // UX-12 (PLAN_V2_1_POLISH): the small after-call card next to the pill, a notification when it can't show
    // (after_call_card.rs).
    "v21_aftercall_card",
    // UX-17 (PLAN_V2_1_POLISH): the Library's preview pane, a row opening beside the list from 1280 px.
    "v21_preview_pane",
    // Call Assistant screen help (CA-C1, CA-C2) and its project folder (CA-C4): off until the owner turns them on.
    "ca_screen_help",
    "ca_project_folder",
    // CA-A6 (PLAN_CALL_ASSISTANT): the "Record?" prompt's second look (detect::PROMPT_FLAG).
    "ca_mic_prompt_v2",
    // CA-A4/CA-A5: every EchoLedger window private in calls by default, each with its own toggle (privacy::share).
    "ca_privacy_v2",
    // CA-A2 (PLAN_CALL_ASSISTANT): the Call Assistant's card v2, Natural first, fewer buttons.
    "ca_card_v2",
    // CA-A1: the assistant's new name, "Call Assistant", in the menus (the tray, the Dock, the menu bar's Call menu and
    // the Jump List; assist::stop::named).
    "ca_names",
    // CA-B1/CA-B2 (V23-22): the Assistant page with three equal choices, the composer's two boxes and Get ready's result.
    "ca_prep_v2",
    // CA-A10 (V23-15/V23-22): Light, Standard and Best, and Call Assistant's rows on the plan sheet.
    "ca_tiers",
    // V23-33 (API_ASSIST 1.10.4): Show on my phone in the card's ⋯ menu, and Let my phone press Help me now.
    "ca_phone_view",
    // RD-1 (contract 2.0.0-bm): the captions and the card small by default, in sizes S, M and L (overlay::floating).
    "ui_compact_floating",
    // ROW_MENU.md (RM2): rows with one chevron and one menu of the app's own, kept inside the window, and selection mode.
    "row_menu_v2",
    // Labels v2 (contract 2.0.0-ce): label icons, the searchable Labels list, labels as chips on the rows.
    "labels_v2",
    // R3 (contract 2.0.0-cc): a request link's message page: its settings on the link, and Submissions.
    "request_messages",
    // Contract 2.0.0-cg: the person's own sidebar, hidden, shown and reordered (crate::sidebar, the window's rail).
    "sidebar_custom",
    // Madad (docs/MADAD_CONTRACT.md), all off until it is ready: translated captions, the red line under words that were
    // not heard surely, the translation read aloud in the person's own headphones, and "Read only".
    "gt_captions",
    "gt_doubt",
    "gt_voice",
    "gt_read_only",
    // The new call window, its strip with Check and What to say, People & projects, and agreements both sides confirm.
    "md_window",
    "md_check",
    "md_people",
    "md_agreed",
    // After a call: "What now?" and the page for the other person (docs/MADAD_API.md, AG-05).
    "md_page",
    // Numbers are kept from the speech engines (MQ-12): the window says so under a name with a number in it.
    "gt_numbers",
];

/// The event the window hears when the cached flags change.
pub const EVENT: &str = "ui:flags";

/// Tests only: `ECHOLEDGER_TEST_CA_FLAGS_ON=1 cargo test --lib` runs the core's tests with every Call Assistant flag
/// (`ca_*`) on, whatever the server says, as the owner will turn them on together ([`ca_flags_on_in_tests`]).
pub const CA_FLAGS_ON_ENV: &str = "ECHOLEDGER_TEST_CA_FLAGS_ON";

/// Whether every `ca_*` flag reads on ([`CA_FLAGS_ON_ENV`]). Only the core's own tests read the variable: in an app, an
/// integration test or a build it is always false.
pub fn ca_flags_on_in_tests() -> bool {
    cfg!(test) && std::env::var(CA_FLAGS_ON_ENV).is_ok_and(|v| v == "1")
}

/// A test build's own switches: the names in `ECHOLEDGER_TEST_FLAGS`, with commas, as the app was BUILT. They are on
/// whatever the server says ([`test_flags`]), for the window too, which hears them like any other. Only the builds of the
/// branches `ci/madad-…` are given any (desktop-mac.yml, desktop-windows.yml); an app that is released has none, and
/// nothing set on the computer it runs on changes that.
pub const TEST_BUILD: Option<&str> = option_env!("ECHOLEDGER_TEST_FLAGS");

/// The flags such a list turns on (pure), in [`KNOWN`]'s order: Madad's only (`md_…`, `gt_…`). Any other name, one this
/// app does not know, and no list at all turn on nothing.
pub fn test_flags(list: Option<&str>) -> Vec<&'static str> {
    let named = |name: &str| list.is_some_and(|list| list.split(',').any(|given| given.trim() == name));
    KNOWN.into_iter().filter(|name| (name.starts_with("md_") || name.starts_with("gt_")) && named(name)).collect()
}

/// The first line a test build writes: which switches it has on by itself. None in any other build.
pub fn test_build_line(list: Option<&str>) -> Option<String> {
    let on = test_flags(list);
    (!on.is_empty()).then(|| format!("Test build: {}", on.join(", ")))
}

/// The flags as the window reads them: every known flag, on or off, the person's "classic" choice, and the design
/// switch (contract 2.0.0-g; `null` from an older server, which shows only the 2.0.0-a switch).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct UiFlags {
    #[serde(rename = "ui_flags")]
    pub flags: BTreeMap<String, bool>,
    #[serde(rename = "ui_classic")]
    pub classic: bool,
    #[serde(rename = "ui_design")]
    pub design: Option<UiDesign>,
    /// The server's flags are in: false only at start, until the first config read has ended (answered, failed, or
    /// nobody signed in to read for: [`heard`]). Flags read from a server's answer are heard.
    #[serde(rename = "ui_heard")]
    pub heard: bool,
}

/// The design switch (contract 2.0.0-g, docs/API.md "The design switch"): what the person chose (`v2`, `classic`, or
/// never), which design they see now, and which of the two Settings rows to show.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, serde::Deserialize)]
pub struct UiDesign {
    #[serde(default)]
    pub choice: Option<String>,
    #[serde(default)]
    pub current: String,
    #[serde(default)]
    pub can_try: bool,
    #[serde(default)]
    pub can_switch_back: bool,
}

impl UiDesign {
    /// The block as sent, made safe (pure): a choice other than `v2` or `classic` is none, a `current` other than `v2`
    /// is `classic`, and anything that is not such an object is none.
    pub fn read(raw: Option<&serde_json::Value>) -> Option<Self> {
        let object = raw?.as_object()?;
        let word = |key: &str| object.get(key).and_then(serde_json::Value::as_str);
        let yes = |key: &str| object.get(key) == Some(&serde_json::Value::Bool(true));
        Some(UiDesign {
            choice: word("choice").filter(|c| matches!(*c, "v2" | "classic")).map(str::to_string),
            current: if word("current") == Some("v2") { "v2" } else { "classic" }.to_string(),
            can_try: yes("can_try"),
            can_switch_back: yes("can_switch_back"),
        })
    }
}

impl Default for UiFlags {
    /// Everything off, not heard: the app before the first config read has ended.
    fn default() -> Self {
        Self { heard: false, ..Self::read(None, false) }
    }
}

impl UiFlags {
    /// From the server's `ui_flags` object: a known flag is on only when it is exactly `true`; unknown names, other
    /// values and a missing or malformed object count as off ([`Self::read_with`], with the tests' switch). A test build
    /// has its own on besides ([`TEST_BUILD`]).
    pub fn read(raw: Option<&serde_json::Value>, classic: bool) -> Self {
        Self::read_with(raw, classic, ca_flags_on_in_tests()).with_test_flags(TEST_BUILD)
    }

    /// The same with the switches of a test build on (pure, [`test_flags`]).
    pub fn with_test_flags(mut self, list: Option<&str>) -> Self {
        self.flags.extend(test_flags(list).into_iter().map(|name| (name.to_string(), true)));
        self
    }

    /// [`Self::read`] (pure), with every `ca_*` flag on when `all_ca` ([`ca_flags_on_in_tests`]).
    pub fn read_with(raw: Option<&serde_json::Value>, classic: bool, all_ca: bool) -> Self {
        let object = raw.and_then(serde_json::Value::as_object);
        let flags = KNOWN
            .iter()
            .map(|name| {
                let sent = object.and_then(|o| o.get(*name)).is_some_and(|v| *v == serde_json::Value::Bool(true));
                ((*name).to_string(), sent || (all_ca && name.starts_with("ca_")))
            })
            .collect();
        UiFlags { flags, classic, design: None, heard: true }
    }

    /// The same with the design switch's block (contract 2.0.0-g), as sent.
    pub fn with_design(mut self, raw: Option<&serde_json::Value>) -> Self {
        self.design = UiDesign::read(raw);
        self
    }

    pub fn is_on(&self, name: &str) -> bool {
        self.flags.get(name).copied().unwrap_or(false)
    }

    /// Settings shows "Switch back to classic" while any redesigned screen is on for this person (or classic is chosen,
    /// so it can be switched back).
    pub fn offers_classic_switch(&self) -> bool {
        self.classic || self.flags.iter().any(|(name, on)| *on && name.starts_with("ui_v2."))
    }
}

/// A switch that is on unless the server turns it off (pure): on when `ui_flags` lacks it (an older server, a flag not
/// registered yet), holds anything but `false`, or isn't an object; off only for exactly `false`. Unlike [`KNOWN`]'s
/// flags it never reaches the window (`audio::sound_route::FLAG`).
pub fn on_unless_off(raw: Option<&serde_json::Value>, name: &str) -> bool {
    raw.and_then(|flags| flags.get(name)) != Some(&serde_json::Value::Bool(false))
}

/// The flags of the last config read: all off before the first one, heard once the start's read has ended ([`heard`]).
pub fn cached(state: &crate::AppState) -> UiFlags {
    let config = state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref().map(crate::net::models::ServerConfig::ui);
    config.unwrap_or_else(|| UiFlags { heard: state.flags_heard.load(std::sync::atomic::Ordering::SeqCst), ..UiFlags::default() })
}

/// The start's config read has ended, however it went (answered, failed, nobody signed in): the flags are heard, and
/// the window is told (`ui:flags`) even when none changed, so it never waits for an answer that already came.
pub fn heard(app: &AppHandle) {
    app.state::<crate::AppState>().flags_heard.store(true, std::sync::atomic::Ordering::SeqCst);
    announce(app);
}

/// The flags last announced as `ui:flags`, to say only a change.
#[derive(Default)]
pub struct Announced(Mutex<Option<UiFlags>>);

/// A change of the announced flags: the flags now, and the ones announced before them (all off before the first).
#[derive(Clone, Debug, PartialEq)]
pub struct Change {
    pub now: UiFlags,
    pub before: UiFlags,
}

impl Change {
    /// `name` was on and is off with this change (a change of any other flag never says it).
    pub fn turned_off(&self, name: &str) -> bool {
        self.before.is_on(name) && !self.now.is_on(name)
    }

    /// `name` was off and is on with this change.
    pub fn turned_on(&self, name: &str) -> bool {
        !self.before.is_on(name) && self.now.is_on(name)
    }
}

impl Announced {
    /// The flags when they differ from the ones announced last, with those (pure apart from remembering them); none the
    /// first time when they are all off (nothing changed for the window, which starts with everything off).
    pub fn changed(&self, now: UiFlags) -> Option<Change> {
        let mut last = self.0.lock().unwrap_or_else(|p| p.into_inner());
        let before = last.clone().unwrap_or_default();
        *last = Some(now.clone());
        (before != now).then_some(Change { now, before })
    }
}

/// Tells the window (`ui:flags`) when the cached flags changed. Called with every status update, which follows every
/// config read.
pub fn announce(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let flags = cached(&state);
    // `live_assist` turned off for this person: a session that runs ends.
    crate::assist::live::stop_unless_enabled(app, &flags);
    if let Some(change) = state.ui_announced.changed(flags) {
        let flags = change.now.clone();
        // The main window's own title row on Windows follows its flag at once (wintitle.rs).
        crate::wintitle::follow(app, &flags);
        // CA-A4: every window's screen-share policy follows `ca_privacy_v2` at once.
        crate::privacy::flag_changed(app, flags.is_on("ca_privacy_v2"));
        // The call window: turned off, both its windows close at once and nothing listens (overlay::call).
        crate::overlay::call::follow_flag(app, flags.is_on(crate::overlay::call::FLAG));
        // V23-33: Show on my phone turned off during a call closes the phone's view at once and tells the card; only
        // that flag going from on to off does. Turned on again, a card opened after it follows its own flags.
        if change.turned_off(crate::assist::live::PHONE_FLAG) {
            crate::assist::live::phone_flag_turned_off(app);
        } else if change.turned_on(crate::assist::live::PHONE_FLAG) {
            crate::assist::live::phone_flag_turned_on(app);
        }
        // CA-A1: the Jump List's Call Assistant follows `ca_names` (the tray and the Dock follow the status).
        crate::taskbar::jump_list_again(app);
        // Turned on: the scheduled preps get their arming timers.
        if crate::assist::enabled(&flags) {
            crate::assist::live::rearm(app);
        }
        // The record of the call is there only while the call window's switch is on (madad).
        crate::madad::follow_flag(app, flags.is_on(crate::madad::FLAG));
        // "Read only" turned off: a call that is read ends.
        crate::read_only::app::follow_flag(app, flags.is_on(crate::read_only::app::FLAG));
        let _ = app.emit(EVENT, flags);
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn known_flags_are_read_unknown_ignored_and_missing_ones_off() {
        let flags = UiFlags::read(Some(&json!({"ui_v2.shell": true, "ui_v2.home": false, "ui_v2.library": "yes", "ui_v2.future": true, "live_assist": true})), false);
        assert!(flags.is_on("ui_v2.shell"));
        assert!(!flags.is_on("ui_v2.home"));
        assert!(!flags.is_on("ui_v2.library"), "only true is on");
        assert!(flags.is_on("live_assist"));
        assert!(!flags.flags.contains_key("ui_v2.future"), "a flag the app does not know is ignored");
        assert_eq!(flags.flags.len(), KNOWN.len(), "every known flag is listed");
        assert!(!flags.is_on("ui_v2.settings"), "missing from the answer: off");
        for raw in [None, Some(json!(null)), Some(json!([true])), Some(json!("on"))] {
            // With every Call Assistant flag on (the tests' switch), only those.
            let on: Vec<String> = UiFlags::read(raw.as_ref(), false).flags.into_iter().filter(|(_, on)| *on).map(|(name, _)| name).collect();
            assert!(on.iter().all(|name| ca_flags_on_in_tests() && name.starts_with("ca_")), "{raw:?}: {on:?}");
        }
        assert_eq!(UiFlags { heard: true, ..UiFlags::default() }, UiFlags::read(None, false), "as sent: heard");
    }

    #[test]
    fn the_tests_switch_turns_on_every_call_assistant_flag_and_nothing_else() {
        // `ECHOLEDGER_TEST_CA_FLAGS_ON=1 cargo test --lib`: as the owner turns them on together.
        let sent = json!({"ui_v2.shell": true, "ca_names": false, "ca_tiers": true});
        let as_sent = UiFlags::read_with(Some(&sent), false, false);
        let on = |flags: &UiFlags| flags.flags.iter().filter(|(_, on)| **on).map(|(name, _)| name.clone()).collect::<Vec<_>>();
        assert_eq!(on(&as_sent), ["ca_tiers", "ui_v2.shell"]);
        let all = UiFlags::read_with(Some(&sent), false, true);
        let ca: Vec<&str> = KNOWN.iter().copied().filter(|n| n.starts_with("ca_")).collect();
        assert_eq!(ca, ["ca_screen_help", "ca_project_folder", "ca_mic_prompt_v2", "ca_privacy_v2", "ca_card_v2", "ca_names", "ca_prep_v2", "ca_tiers", "ca_phone_view"]);
        assert!(ca.iter().all(|n| all.is_on(n)));
        assert_eq!(on(&all).into_iter().filter(|n| !n.starts_with("ca_")).collect::<Vec<_>>(), ["ui_v2.shell"], "the rest as sent");
        // Only the core's own tests read the variable: an app, an integration test or a build never does.
        let code = include_str!("ui_flags.rs");
        let switch = &code[code.find("pub fn ca_flags_on_in_tests()").unwrap()..];
        assert!(switch[..switch.find("\n}\n").unwrap()].contains("cfg!(test) && std::env::var(CA_FLAGS_ON_ENV)"));
        assert_eq!(CA_FLAGS_ON_ENV, "ECHOLEDGER_TEST_CA_FLAGS_ON");
    }

    #[test]
    fn a_test_build_has_madad_s_named_switches_on_and_any_other_build_none() {
        // This build, and every build that is not given the list: none, and no line about it.
        assert_eq!(TEST_BUILD, None, "these tests are never run with the list");
        for none in [None, Some(""), Some(" , ,")] {
            assert!(test_flags(none).is_empty(), "{none:?}");
            assert_eq!(test_build_line(none), None, "{none:?}");
        }
        // Madad's names only, exactly as the app knows them; everything else in the list is passed over.
        assert_eq!(test_flags(Some("md_window")), ["md_window"]);
        assert_eq!(test_flags(Some(" md_check , gt_captions,md_window,md_window")), ["gt_captions", "md_window", "md_check"]);
        assert!(test_flags(Some("live_assist,ca_card_v2,ui_v2.shell,v21_urdu,projects_v2,md_ear2,md_,gt_,MD_WINDOW,md_window2,md window,*")).is_empty());
        assert_eq!(test_build_line(Some("nothing,md_window,ca_tiers,gt_voice")).as_deref(), Some("Test build: gt_voice, md_window"));
        // On whatever the server says, before its first answer too, and nothing else changes.
        let sent = json!({"ui_v2.home": true, "md_window": false, "md_people": true});
        let as_sent = UiFlags::read_with(Some(&sent), true, false);
        let built = as_sent.clone().with_test_flags(Some("md_window,ca_tiers,md_unknown"));
        assert!(!as_sent.is_on("md_window") && built.is_on("md_window"));
        assert_eq!(built, UiFlags { flags: as_sent.flags.iter().map(|(name, on)| (name.clone(), *on || name == "md_window")).collect(), ..as_sent.clone() });
        assert_eq!(built.flags.len(), KNOWN.len(), "no name is added");
        assert_eq!(as_sent.clone().with_test_flags(None), as_sent);
        // Read as the app is built, never on the computer it runs on; and every way to the flags goes through `read`.
        let code = include_str!("ui_flags.rs").split("#[cfg(test)]\nmod tests {").next().unwrap();
        let name = ["ECHOLEDGER", "TEST_FLAGS"].join("_");
        assert_eq!(code.matches(&format!("option_env!(\"{name}\")")).count(), 1);
        assert!(!code.contains(&format!("var(\"{name}")), "never from the environment of a running app");
        assert!(code.contains("Self::read_with(raw, classic, ca_flags_on_in_tests()).with_test_flags(TEST_BUILD)"));
        assert!(code.contains("Self { heard: false, ..Self::read(None, false) }"));
        // It says so before anything else is written.
        let lib = include_str!("lib.rs");
        let run = &lib[lib.find("pub fn run() {").unwrap()..];
        assert!(run.find("ui_flags::test_build_line(ui_flags::TEST_BUILD)").unwrap() < run.find("rustls::crypto").unwrap());
    }

    #[test]
    fn a_switch_the_server_can_only_turn_off_is_on_until_it_says_false() {
        let name = crate::audio::sound_route::FLAG;
        // Missing (an older server, the flag not registered yet), no flags at all, or not an object: on.
        for raw in [None, Some(json!({})), Some(json!({"ui_v2.shell": true})), Some(json!(null)), Some(json!([false]))] {
            assert!(on_unless_off(raw.as_ref(), name), "{raw:?}");
        }
        assert!(on_unless_off(Some(&json!({name: true})), name));
        assert!(on_unless_off(Some(&json!({name: "no"})), name), "only exactly false turns it off");
        assert!(!on_unless_off(Some(&json!({name: false})), name));
        // It is no interface flag: the window never hears of it, and the tests' switch leaves it alone.
        assert!(!KNOWN.contains(&name));
        assert!(!UiFlags::read_with(Some(&json!({name: true})), false, true).flags.contains_key(name));
    }

    #[test]
    fn the_urdu_flag_reaches_the_window() {
        // Desktop Urdu: the server's v21_urdu is on for the window only when this list knows it.
        assert!(UiFlags::read(Some(&json!({"v21_urdu": true})), false).is_on("v21_urdu"));
        assert!(!UiFlags::read(Some(&json!({"v21_urdu": false})), false).is_on("v21_urdu"));
    }

    #[test]
    fn the_window_gets_the_shape_its_adapter_reads() {
        // desktop/src/v2/flags.ts: { ui_flags: { "<name>": bool, … }, ui_classic: bool }
        let json = serde_json::to_value(UiFlags::read(Some(&json!({"ui_v2.shell": true})), true)).unwrap();
        assert_eq!(json["ui_flags"]["ui_v2.shell"], true);
        assert_eq!(json["ui_flags"]["live_assist"], false);
        assert_eq!(json["ui_classic"], true);
        assert_eq!(json["ui_design"], serde_json::Value::Null, "an older server: no design switch block");
        assert_eq!(json["ui_heard"], true, "read from an answer");
        assert_eq!(serde_json::to_value(UiFlags::default()).unwrap()["ui_heard"], false, "before the first answer");
        assert_eq!(json.as_object().unwrap().len(), 4);
        let with = serde_json::to_value(UiFlags::default().with_design(Some(&json!({"choice": "v2", "current": "v2", "can_try": false, "can_switch_back": true})))).unwrap();
        assert_eq!(with["ui_design"], json!({"choice": "v2", "current": "v2", "can_try": false, "can_switch_back": true}));
    }

    #[test]
    fn the_design_switch_block_is_read_safely() {
        let read = |raw: serde_json::Value| UiDesign::read(Some(&raw));
        assert_eq!(read(json!({"choice": null, "current": "classic", "can_try": true, "can_switch_back": false})),
            Some(UiDesign { choice: None, current: "classic".into(), can_try: true, can_switch_back: false }));
        assert_eq!(read(json!({"choice": "beta", "current": "v3", "can_try": "yes", "can_switch_back": 1})),
            Some(UiDesign { choice: None, current: "classic".into(), can_try: false, can_switch_back: false }), "unknown values are the safe ones");
        assert_eq!(read(json!("v2")), None);
        assert_eq!(UiDesign::read(None), None);
    }

    #[test]
    fn the_classic_switch_shows_while_any_redesigned_screen_is_on() {
        assert!(!UiFlags::read(Some(&json!({"live_assist": true})), false).offers_classic_switch(), "live_assist is not a screen");
        assert!(UiFlags::read(Some(&json!({"ui_v2.home": true})), false).offers_classic_switch());
        assert!(UiFlags::read(None, true).offers_classic_switch(), "chosen: it can be switched back");
    }

    #[test]
    fn the_window_hears_when_the_flags_are_in_even_when_they_are_all_off() {
        // Design enhancement 1's cold start (run 51436833404): the page took the all-off flags of a core that had not
        // heard from the server yet as an answer, and drew the classic look before the real one.
        let start = UiFlags::default();
        assert!(!start.heard);
        let announced = Announced::default();
        assert_eq!(announced.changed(start.clone()), None, "not heard at first: the window already has that");
        // The read ended with everything off (failed, nobody signed in, or so for this person): told once all the same.
        let in_ = UiFlags { heard: true, ..start.clone() };
        assert_eq!(announced.changed(in_.clone()), Some(Change { now: in_.clone(), before: start }));
        assert_eq!(announced.changed(in_), None, "said once");
        // Every way the start's read ends marks the flags heard, and any config that comes does too.
        let lib = include_str!("lib.rs");
        let startup = &lib[lib.find("let startup = handle.clone();").unwrap()..];
        let startup = &startup[..startup.find("\n            });\n").unwrap()];
        let read = startup.find("if let Ok(config) = api.config().await {").expect("the start's read");
        let after = startup.find("ui_flags::heard(&startup);\n                    let _ = commands::refresh_library_inner").expect("heard after it, however it went");
        let none = startup.find("} else {\n                    // Nobody signed in: no flags to wait for.\n                    ui_flags::heard(&startup);").expect("nobody signed in");
        assert!(read < after && after < none, "{startup}");
        let apply = &lib[lib.find("pub fn apply_config(").unwrap()..];
        assert!(apply[..apply.find("\n    }\n").unwrap()].contains("self.flags_heard.store(true, std::sync::atomic::Ordering::SeqCst);"));
        // Before any config, the cached flags say whether the read ended; heard() tells the window then.
        let code = include_str!("ui_flags.rs");
        let cached = &code[code.find("pub fn cached(").unwrap()..];
        assert!(cached[..cached.find("\n}\n").unwrap()].contains("UiFlags { heard: state.flags_heard.load(std::sync::atomic::Ordering::SeqCst), ..UiFlags::default() }"));
        let told = &code[code.find("pub fn heard(app: &AppHandle) {").unwrap()..];
        let told = &told[..told.find("\n}\n").unwrap()];
        assert!(told.find("flags_heard.store(true").unwrap() < told.find("announce(app);").unwrap(), "{told}");
    }

    #[test]
    fn only_a_change_is_announced() {
        let announced = Announced::default();
        assert_eq!(announced.changed(UiFlags::default()), None, "all off at first: the window already has that");
        let on = UiFlags::read(Some(&json!({"ui_v2.home": true})), false);
        assert_eq!(announced.changed(on.clone()), Some(Change { now: on.clone(), before: UiFlags::default() }));
        assert_eq!(announced.changed(on.clone()), None, "said once");
        let classic = UiFlags::read(None, true);
        assert_eq!(announced.changed(classic.clone()), Some(Change { now: classic, before: on }));
    }

    #[test]
    fn a_flag_turned_off_or_on_is_told_only_by_its_own_change() {
        let phone = crate::assist::live::PHONE_FLAG;
        // As sent, also in the every-flag-on run (`ECHOLEDGER_TEST_CA_FLAGS_ON=1`): the change of one flag is the point.
        let flags = |on: &[&str]| UiFlags::read_with(Some(&serde_json::Value::Object(on.iter().map(|n| ((*n).to_string(), json!(true))).collect())), false, false);
        let announced = Announced::default();
        // All off as sent first: in the every-flag-on run the announcer's own start (the default) has every ca_ flag on.
        let _ = announced.changed(flags(&[]));
        // Off from the start: another flag changing says nothing about it (no companion_off kept for a later card).
        let change = announced.changed(flags(&["ui_v2.home"])).unwrap();
        assert!(!change.turned_off(phone) && !change.turned_on(phone));
        let change = announced.changed(flags(&["ui_v2.home", "ca_privacy_v2"])).unwrap();
        assert!(!change.turned_off(phone) && !change.turned_on(phone));
        // Turned on, then another flag while it stays on, then turned off: each said once.
        assert!(announced.changed(flags(&[phone])).unwrap().turned_on(phone));
        let change = announced.changed(flags(&[phone, "ui_v2.home"])).unwrap();
        assert!(!change.turned_off(phone) && !change.turned_on(phone));
        let change = announced.changed(flags(&["ui_v2.home"])).unwrap();
        assert!(change.turned_off(phone) && !change.turned_on(phone));
        // Off again: changes of the others say nothing more.
        let change = announced.changed(flags(&[])).unwrap();
        assert!(!change.turned_off(phone) && !change.turned_on(phone));
        assert_eq!(announced.changed(flags(&[])), None);
        // The announce acts on the change alone, never on the flag being off.
        let source = include_str!("ui_flags.rs");
        let body = &source[source.find("pub fn announce(app: &AppHandle) {").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("if change.turned_off(crate::assist::live::PHONE_FLAG) {\n            crate::assist::live::phone_flag_turned_off(app);"));
        assert!(body.contains("} else if change.turned_on(crate::assist::live::PHONE_FLAG) {\n            crate::assist::live::phone_flag_turned_on(app);"));
        assert!(!body.contains("flags.is_on(crate::assist::live::PHONE_FLAG)"));
    }
}
