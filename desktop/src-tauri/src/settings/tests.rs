//! Settings defaults, the JSON on disk, and compatibility with older and newer files.

use serde_json::{Value, json};

use super::*;

fn dir() -> tempfile::TempDir {
    tempfile::tempdir().unwrap()
}

fn customised() -> Settings {
    let mut shortcuts = default_map();
    shortcuts.insert(Action::VoiceNote, "Ctrl+Alt+V".into());
    shortcuts.insert(Action::Dictation, "Ctrl+Alt+D".into());
    Settings {
        server_url: Some("https://ledger.example.com".into()),
        pins: vec![
            "sha256/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=".into(),
            "sha256/BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=".into(),
        ],
        device_id: Some("01JB8Q3R0Z5V1K7M9N2P4S6T8W".into()),
        device_name: Some("Büro-PC 🖥️".into()),
        menu_bar_icon: false,
        menu_bar_timer: false,
        dock_badge: false,
        close_quits: true,
        close_tip_shown: true,
        tray_tip_shown: true,
        sign_in_id: Some("6f1d2c3b-4a5e-4f60-8a7b-9c0d1e2f3a4b".into()),
        install_id: Some("3f1c5e0b7a9d2c4e6f8a0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6f7a8b9c0d1e".into()),
        shortcuts,
        shortcuts_version: crate::shortcuts::SHORTCUTS_VERSION,
        captions_on_record: false,
        auto_mode: false,
        assist_every_call: true,
        recording_reminder: false,
        hide_from_sharing: ShareHiding::Floating,
        main_share_hide: Some(crate::privacy::share::MainHide { until: crate::privacy::share::HideUntil::At { at_ms: 1_795_000_000_000 }, since_ms: 1_794_999_100_000 }),
        share_notice: true,
        old_windows_sharing: OldWindowsSharing::Show,
        share_one_window: true,
        send_diagnostics: true,
        overlay_corner: Corner::TopLeft,
        autostart: true,
        dictation_output: "clipboard".into(),
        client_id: Some("01JB8Q4C1D2E3F4G5H6J7K8M9N".into()),
        consent_acknowledged: true,
        after_call: AfterCall::Ask,
        after_call_notice: true,
        ask_when: crate::settings::AskWhen::Start,
        call_window_opens: crate::settings::CallWindowOpens::WithFile,
        card_hint_seen: true,
        card_streak: Some(crate::after_call::CardStreak { choice: crate::after_call::CallChoice::Audio, count: 2 }),
        always_offered: true,
        skip_calls_shorter_than_s: 30,
        caption_lines: 5,
        pill_position: Some(PillPosition { x: -1_520, y: 64 }),
        pill_displays: vec![crate::overlay::geometry::DisplaySpot { display: [-1_920, 0, 1_920, 1_040], at: PillPosition { x: -1_520, y: 64 } }],
        assist_card_position: Some(PillPosition { x: 880, y: 40 }),
        assist_card_offset: Some(PillPosition { x: -104, y: 92 }),
        assist_hint_level: Some("natural".into()),
        assist_thinking: Some("more".into()),
        assist_answer_languages: [("01JB8Q4C1D2E3F4G5H6J7K8M9P".to_string(), "roman_urdu".to_string())].into(),
        assist_screen_help: true,
        assist_phone_actions: false,
        error_reports: false,
        screen_help_target: "mine".into(),
        assist_style_reset: true,
        assist_headphones_tip: true,
        caption_offset: Some(PillPosition { x: 40, y: -160 }),
        caption_place: Some(crate::overlay::place::WindowPlace { x: -1_480, y: 700, w: 520.0, h: 96.0 }),
        caption_place_share_line: true,
        private_calls_migrated: true,
        private_calls_notice: true,
        assist_card_place: Some(crate::overlay::place::WindowPlace { x: 900, y: 120, w: 610.0, h: 420.0 }),
        dictation_place: Some(crate::overlay::place::WindowPlace { x: 600, y: 32, w: 320.0, h: 52.0 }),
        after_call_place: Some(crate::overlay::place::WindowPlace { x: 1_060, y: 780, w: 344.0, h: 96.0 }),
        floating_places: crate::overlay::compact::FloatPlaces {
            captions: vec![crate::overlay::compact::FloatSpot {
                display: [0, 25, 1440, 875],
                body: crate::overlay::compact::Rect { x: 40.0, y: 500.0, width: 520.0, height: 120.0 },
                size: Some(crate::overlay::compact::FloatSize::M),
            }],
            assist: vec![crate::overlay::compact::FloatSpot {
                display: [1440, 0, 1920, 1080],
                body: crate::overlay::compact::Rect { x: 24.0, y: 56.0, width: 500.0, height: 300.0 },
                size: None,
            }],
        },
        ask_unknown_apps: true,
        site_rules: vec![crate::detect::sites::SiteRule {
            id: "6f1c2d3e-4b5a-4c7d-8e9f-0a1b2c3d4e5f".into(),
            app: "never".into(),
            host: Some("notes.example.test".into()),
            title_prefix: None,
            title_contains: Some("Private notes".into()),
            title_equals: None,
            priority: 100,
            enabled: true,
            label: Some("Notes".into()),
        }],
        browser_automation: true,
        browser_automation_asked: true,
        auto_record_apps: HashMap::from([("zoom".to_string(), false)]),
        caption_style: CaptionStyle {
            size: CaptionSize::Large,
            width: CaptionWidth::Wide,
            opacity: 60,
            compact: true,
            auto_hide_seconds: 10,
            me_color: Some("#22c55e".into()),
            client_color: None,
        },
        input_device: Some("{0.0.1.00000000}.{4b3c5f0e-usb-headset}".into()),
        far_side_warning: false,
        transcription_language: Some("ur".into()),
        dictation_mode: "push_to_talk".into(),
        dictation_cleanup: false,
        dictation_sounds: false,
        dictation_replacements: vec![crate::dictation::rules::Replacement { from: "asap".into(), to: "as soon as possible".into() }],
        dictation_snippets: vec![crate::dictation::rules::Snippet { trigger: "sig".into(), text: "Regards".into() }],
        app_lock: true,
        lock_after_minutes: 15,
        activity_notifications: false,
        quiet_hours: true,
        quiet_from: "23:30".into(),
        quiet_to: "06:15".into(),
        notification_categories: HashMap::from([("sharing".to_string(), false)]),
        notification_sounds: HashMap::from([("recording".to_string(), false)]),
        onboarding_done: true,
        screen_moments: false,
        screen_target: "whole_screen".into(),
        screen_excluded_apps: vec!["Signal.exe".into()],
        screen_auto_off: vec!["zoom".into()],
        screens_during: ScreensDuring::AllMeetings,
    }
}
// ---- Defaults --------------------------------------------------------------------------------------------------

#[test]
fn a_fresh_install_has_the_documented_defaults() {
    let s = Settings::default();
    assert_eq!(
        (s.server_url, s.device_id, s.device_name, s.client_id),
        (None, None, None, None)
    );
    assert!(s.pins.is_empty());
    assert!(s.captions_on_record, "captions open with a recording");
    assert!(s.auto_mode, "auto mode is on");
    assert_eq!(s.hide_from_sharing, ShareHiding::All, "the other floating windows are hidden from screen sharing");
    assert_eq!(s.old_windows_sharing, OldWindowsSharing::BlackBox);
    assert!(!s.share_one_window);
    assert!(!s.send_diagnostics, "diagnostics are sent only once the person turns them on");
    assert!(!s.autostart);
    assert!(!s.consent_acknowledged);
    assert_eq!(s.overlay_corner, Corner::BottomRight);
    assert_eq!(s.dictation_output, "type");
    assert_eq!(s.shortcuts, default_map());
    assert_eq!(s.shortcuts.len(), 13, "voice note has no default shortcut; Help me now, Look at screen and the three window sizes have theirs");
    assert!(!s.ask_unknown_apps, "the unknown-app chip is off by default");
    assert!(s.site_rules.is_empty(), "built-in site rules are never stored");
    assert!(!s.browser_automation, "reading browser tabs is opt-in");
    assert_eq!(s.after_call, AfterCall::Ask, "permission first: the card asks (contract 1.8.0-e)");
    assert_eq!(s.skip_calls_shorter_than_s, 10, "automatic calls under 10 s are skipped");
    assert_eq!(s.caption_lines, 3);
    assert_eq!(s.pill_position, None, "the pill starts at the top centre");
    assert!(s.auto_record_apps.is_empty(), "every call app records automatically");
    assert_eq!(s.caption_style, CaptionStyle::default());
    assert_eq!((s.caption_style.size, s.caption_style.width, s.caption_style.opacity), (CaptionSize::Medium, CaptionWidth::Normal, 85));
    assert_eq!(s.caption_style.auto_hide_seconds, 0, "captions stay shown");
    assert_eq!(s.input_device, None, "the system default microphone");
    assert!(s.far_side_warning, "the silent-other-side warning is on");
    assert_eq!(s.transcription_language, None, "the client's or the console's language, else automatic");
    assert_eq!((s.dictation_mode.as_str(), s.dictation_cleanup, s.dictation_sounds), ("toggle", true, true));
    assert!(s.dictation_replacements.is_empty() && s.dictation_snippets.is_empty());
    assert!(s.screen_moments, "screen moments are on, shown in the pill with one-tap pause");
    assert_eq!(s.screen_target, "meeting_window", "the meeting window, not the whole screen");
    assert!(s.assist_phone_actions, "Let my phone press Help me now is on (V23-33)");
    assert!(s.screen_excluded_apps.iter().any(|a| a == "1Password") && s.screen_excluded_apps.iter().any(|a| a == "Bitwarden"), "password managers are excluded");
}

#[test]
fn screen_moments_settings_load_tolerantly() {
    let s = Settings::from_value(json!({"screenTarget": "everything", "screenExcludedApps": ["  Signal.exe ", "", "signal", 7, "x".repeat(101)], "screenMoments": "yes"}));
    assert_eq!(s.screen_target, "meeting_window", "an unknown target is the meeting window");
    assert_eq!(s.screen_excluded_apps, vec!["Signal.exe".to_string()], "trimmed, no repeats, nothing too long or not a name");
    assert!(s.screen_moments, "a value of the wrong type keeps the default");
    let whole = Settings::from_value(json!({"screenTarget": "whole_screen", "screenExcludedApps": []}));
    assert_eq!(whole.screen_target, "whole_screen");
    assert!(whole.screen_excluded_apps.is_empty(), "the person may take every app off the list");
}

#[test]
fn screens_are_on_during_calls_by_default_and_a_choice_the_person_made_stays() {
    assert_eq!(Settings::default().screens_during, ScreensDuring::Calls, "off for a meeting started by hand, on during calls");
    // A file from before SCR-01: the new default; screens turned off there stay off.
    let before = Settings::from_value(json!({"screenMoments": true, "deviceId": "d1"}));
    assert!(before.screen_moments);
    assert_eq!(before.screens_during, ScreensDuring::Calls);
    let off = Settings::from_value(json!({"screenMoments": false, "deviceId": "d1"}));
    assert!(!off.screen_moments, "an explicit off is kept");
    // Every meeting, once chosen, is kept; a value this version doesn't know keeps the default.
    let every = Settings::from_value(json!({"screensDuring": "all_meetings"}));
    assert_eq!(every.screens_during, ScreensDuring::AllMeetings);
    assert_eq!(serde_json::to_value(&every).unwrap()["screensDuring"], "all_meetings");
    assert_eq!(Settings::from_value(json!({"screensDuring": "sometimes"})).screens_during, ScreensDuring::Calls);
}

#[test]
fn defaults_are_what_a_missing_or_empty_object_deserialises_to() {
    assert_eq!(
        serde_json::from_value::<Settings>(json!({})).unwrap(),
        Settings::default()
    );
}

#[test]
fn the_call_window_stays_for_every_call_unless_the_person_chose_otherwise() {
    use crate::settings::CallWindowOpens::{Always, Never, WithFile};
    assert_eq!(Settings::default().call_window_opens, Always);
    for (choice, wire, without, with) in [(Always, "always", true, true), (WithFile, "with_file", false, true), (Never, "never", false, false)] {
        assert_eq!((choice.stays(false), choice.stays(true)), (without, with), "{wire}");
        assert_eq!(Settings::from_value(json!({ "callWindowOpens": wire })).call_window_opens, choice);
    }
}

// ---- Wire format -----------------------------------------------------------------------------------------------

#[test]
fn keys_are_camel_case_and_shortcut_names_snake_case() {
    let v = serde_json::to_value(customised()).unwrap();
    let mut keys: Vec<&str> = v.as_object().unwrap().keys().map(String::as_str).collect();
    keys.sort_unstable();
    assert_eq!(
        keys,
        [
            "activityNotifications",
            "afterCall",
            "afterCallNotice",
            "afterCallPlace",
            "alwaysOffered",
            "appLock",
            "askUnknownApps",
            "askWhen",
            "assistAnswerLanguages",
            "assistCardOffset",
            "assistCardPlace",
            "assistCardPosition",
            "assistEveryCall",
            "assistHeadphonesTip",
            "assistHintLevel",
            "assistPhoneActions",
            "assistScreenHelp",
            "assistStyleReset",
            "assistThinking",
            "autoMode",
            "autoRecordApps",
            "autostart",
            "browserAutomation",
            "browserAutomationAsked",
            "callWindowOpens",
            "captionLines",
            "captionOffset",
            "captionPlace",
            "captionPlaceShareLine",
            "captionStyle",
            "captionsOnRecord",
            "cardHintSeen",
            "cardStreak",
            "clientId",
            "closeQuits",
            "closeTipShown",
            "consentAcknowledged",
            "deviceId",
            "deviceName",
            "dictationCleanup",
            "dictationMode",
            "dictationOutput",
            "dictationPlace",
            "dictationReplacements",
            "dictationSnippets",
            "dictationSounds",
            "dockBadge",
            "errorReports",
            "farSideWarning",
            "floatingPlaces",
            "hideFromSharing",
            "inputDevice",
            "installId",
            "lockAfterMinutes",
            "mainShareHide",
            "menuBarIcon",
            "menuBarTimer",
            "notificationCategories",
            "notificationSounds",
            "oldWindowsSharing",
            "onboardingDone",
            "overlayCorner",
            "pillDisplays",
            "pillPosition",
            "pins",
            "privateCallsMigrated",
            "privateCallsNotice",
            "quietFrom",
            "quietHours",
            "quietTo",
            "recordingReminder",
            "screenAutoOff",
            "screenExcludedApps",
            "screenHelpTarget",
            "screenMoments",
            "screenTarget",
            "screensDuring",
            "sendDiagnostics",
            "serverUrl",
            "shareNotice",
            "shareOneWindow",
            "shortcuts",
            "shortcutsVersion",
            "signInId",
            "siteRules",
            "skipCallsShorterThanS",
            "transcriptionLanguage",
            "trayTipShown"
        ]
    );
    assert_eq!(keys.len(), 88, "section 4.7 of the IPC contract, the one-time Private during calls migration and its line (V23-11), the Automation permission asked once (CA-A6), whether the captions' saved place holds their screen-share line (CA-A4), with the call choice's four keys, the sign-in id, FIX-11's three (the menu bar icon, its timer, the Dock's number), FIX-12's three (closing, its tip, the tray tip), the pill's place per display, the shortcuts' version, the apps whose slides are not captured automatically (MOM-01), the captions' and the Live Assist card's places relative to the pill (PILL-06), which recordings keep screens (SCR-01), where the person dragged or resized the captions and the card, where the dictation capsule was dragged to, and the Live Assist card's last style and thinking level, whether Live Assist helps on every call, the recording reminder (PR-H07), and whether the card's choices went back to Natural once (CA-A2), the prep's Screen help switch (CA-C1), what screen help looks at (V23-17), the language the card answers in for each prep (V23-22), Let my phone press Help me now (V23-33), whether headphones were suggested (V23-27) and where the captions and the card small by default were left on each display (RD-1), Send error reports (error_reports.rs), for which calls the call window stays open (Madad), and where the card after a call was left");
    assert_eq!(v["mainShareHide"], json!({"until": {"kind": "at", "at_ms": 1_795_000_000_000_i64}, "sinceMs": 1_794_999_100_000_i64}));
    assert_eq!(v["dictationMode"], "push_to_talk");
    assert_eq!(v["dictationReplacements"][0]["to"], "as soon as possible");
    assert_eq!(v["transcriptionLanguage"], "ur");
    assert_eq!(v["autoRecordApps"], json!({"zoom": false}));
    assert_eq!(
        v["captionStyle"],
        json!({"size": "large", "width": "wide", "opacity": 60, "compact": true, "autoHideSeconds": 10, "meColor": "#22c55e", "clientColor": null})
    );
    assert_eq!(v["afterCall"], "ask");
    assert_eq!(v["skipCallsShorterThanS"], 30);
    assert_eq!(v["captionLines"], 5);
    assert_eq!(v["pillPosition"], json!({"x": -1_520, "y": 64}));
    assert_eq!(v["siteRules"][0]["titleContains"], "Private notes");
    assert!(v["siteRules"][0]["titleEquals"].is_null());
    assert_eq!(v["siteRules"][0]["label"], "Notes");
    assert_eq!(v["overlayCorner"], "top_left");
    assert_eq!(v["shortcuts"]["voice_note"], "Ctrl+Alt+V");
    assert_eq!(
        v["shortcuts"]["toggle_captions"],
        "CommandOrControl+Shift+Space"
    );
}

#[test]
fn every_field_the_ui_declares_exists_and_vice_versa() {
    let ts = std::fs::read_to_string(
        std::path::Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("..")
            .join("src")
            .join("lib")
            .join("ipc.ts"),
    )
    .expect("ipc.ts");
    let start = ts
        .find("export interface Settings")
        .expect("Settings interface");
    let body: String = ts[start..]
        .lines()
        .skip(1)
        .take_while(|l| !l.starts_with('}'))
        .collect::<Vec<_>>()
        .join("\n");
    let declared: Vec<&str> = body
        .lines()
        .filter_map(|l| l.trim().split(':').next())
        .filter(|k| !k.is_empty())
        .collect();
    let serialised = serde_json::to_value(Settings::default()).unwrap();
    let mut produced: Vec<&str> = serialised
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    let mut declared_sorted = declared.clone();
    produced.sort_unstable();
    declared_sorted.sort_unstable();
    assert_eq!(
        produced, declared_sorted,
        "Rust Settings vs the TypeScript interface"
    );
}

// ---- Persistence -----------------------------------------------------------------------------------------------

#[test]
fn every_setting_survives_a_save_and_load() {
    let d = dir();
    let path = d.path().join("settings.json");
    let original = customised();
    original.save(&path).unwrap();
    assert_eq!(Settings::load(&path), original);
}

#[test]
fn saving_writes_readable_json_and_leaves_no_temporary_file() {
    let d = dir();
    let path = d.path().join("settings.json");
    Settings::default().save(&path).unwrap();
    let text = std::fs::read_to_string(&path).unwrap();
    assert!(
        text.contains('\n'),
        "pretty-printed so it can be inspected by hand"
    );
    assert!(serde_json::from_str::<Value>(&text).is_ok());
    assert!(!d.path().join("settings.json.tmp").exists());
    let names: Vec<_> = std::fs::read_dir(d.path())
        .unwrap()
        .map(|e| e.unwrap().file_name())
        .collect();
    assert_eq!(names.len(), 1, "{names:?}");
}

#[test]
fn saving_replaces_the_previous_file() {
    let d = dir();
    let path = d.path().join("settings.json");
    customised().save(&path).unwrap();
    Settings::default().save(&path).unwrap();
    assert_eq!(Settings::load(&path), Settings::default());
}

#[test]
fn saving_into_a_missing_directory_fails_without_panicking() {
    let d = dir();
    assert!(
        Settings::default()
            .save(&d.path().join("nope").join("settings.json"))
            .is_err()
    );
}

#[test]
fn a_failed_save_leaves_the_existing_file_untouched() {
    let d = dir();
    let path = d.path().join("settings.json");
    customised().save(&path).unwrap();
    // Occupy the temporary file's name with a directory so the new copy cannot be written.
    std::fs::create_dir(d.path().join("settings.json.tmp")).unwrap();
    assert!(Settings::default().save(&path).is_err());
    assert_eq!(
        Settings::load(&path),
        customised(),
        "the previous settings must still be intact"
    );
}

#[test]
fn a_missing_empty_or_corrupt_file_loads_the_defaults() {
    let d = dir();
    let path = d.path().join("settings.json");
    assert_eq!(Settings::load(&path), Settings::default());
    for content in ["", "   ", "not json", "{", "[]", "null", "42", "\"text\""] {
        std::fs::write(&path, content).unwrap();
        assert_eq!(Settings::load(&path), Settings::default(), "{content:?}");
    }
    std::fs::write(&path, [0xff, 0xfe, 0x00, 0x01]).unwrap();
    assert_eq!(Settings::load(&path), Settings::default(), "binary garbage");
}

// ---- Compatibility ---------------------------------------------------------------------------------------------

#[test]
fn a_file_with_only_some_fields_keeps_the_defaults_for_the_rest() {
    let d = dir();
    let path = d.path().join("settings.json");
    std::fs::write(
        &path,
        r#"{"autoMode": false, "serverUrl": "https://ledger.example.com"}"#,
    )
    .unwrap();
    let s = Settings::load(&path);
    assert!(!s.auto_mode);
    assert_eq!(s.server_url.as_deref(), Some("https://ledger.example.com"));
    assert!(s.captions_on_record && s.hide_from_sharing == ShareHiding::All);
    assert_eq!(s.overlay_corner, Corner::BottomRight);
    assert_eq!(s.shortcuts, default_map());
}

#[test]
fn fields_from_a_newer_version_are_ignored() {
    let d = dir();
    let path = d.path().join("settings.json");
    std::fs::write(&path, r#"{"autoMode": false, "theme": "solarized", "experimental": {"a": [1, 2, 3]}, "serverUrl": "https://ledger.example.com"}"#).unwrap();
    let s = Settings::load(&path);
    assert!(!s.auto_mode);
    assert_eq!(s.server_url.as_deref(), Some("https://ledger.example.com"));
}

#[test]
fn explicit_nulls_for_optional_fields_are_accepted() {
    let s: Settings = serde_json::from_value(
        json!({"serverUrl": null, "deviceId": null, "deviceName": null, "clientId": null}),
    )
    .unwrap();
    assert_eq!(s, Settings::default());
}

#[test]
fn a_shortcut_for_an_action_this_version_does_not_know_does_not_discard_the_pairing() {
    // Opening a settings file written by a newer build (or one edited by hand) must not reset the server URL and pins.
    let d = dir();
    let path = d.path().join("settings.json");
    std::fs::write(
        &path,
        r#"{"serverUrl": "https://ledger.example.com", "pins": ["sha256/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="],
            "shortcuts": {"toggle_captions": "Ctrl+Shift+K", "pause_recording": "Ctrl+Shift+P"}}"#,
    )
    .unwrap();
    let s = Settings::load(&path);
    assert_eq!(
        s.server_url.as_deref(),
        Some("https://ledger.example.com"),
        "the whole file was thrown away"
    );
    assert_eq!(s.pins.len(), 1);
}

#[test]
fn an_overlay_corner_this_version_does_not_know_does_not_discard_the_pairing() {
    let d = dir();
    let path = d.path().join("settings.json");
    std::fs::write(
        &path,
        r#"{"serverUrl": "https://ledger.example.com", "overlayCorner": "center"}"#,
    )
    .unwrap();
    let s = Settings::load(&path);
    assert_eq!(
        s.server_url.as_deref(),
        Some("https://ledger.example.com"),
        "the whole file was thrown away"
    );
}

#[test]
fn an_unknown_shortcut_action_is_dropped_and_the_known_ones_are_kept() {
    let s = Settings::from_value(json!({
        "shortcuts": {"toggle_captions": "Ctrl+Shift+K", "pause_recording": "Ctrl+Shift+P", "voice_note": 42}
    }));
    assert_eq!(s.shortcuts.len(), 9, "{:?}", s.shortcuts);
    assert_eq!(s.shortcuts[&Action::ToggleCaptions], "Ctrl+Shift+K");
    assert_eq!(s.shortcuts[&Action::HideAll], "CommandOrControl+Alt+Shift+P");
    assert_eq!(s.shortcuts[&Action::CaptureScreen], crate::shortcuts::CAPTURE_KEYS, "Capture screen now, added later, too");
    assert_eq!(s.shortcuts[&Action::RecordNow], "CommandOrControl+Alt+R", "a shortcut added later gets its default");
    assert_eq!(s.shortcuts[&Action::SmallWindow], "CommandOrControl+Alt+Shift+1", "and the window sizes' keys (RD-1)");
}

#[test]
fn a_shortcut_added_later_never_takes_keys_the_person_gave_another_action() {
    // A file from before the window sizes, whose Mark already has Small window's keys (as ⌘ on a Mac, Ctrl elsewhere).
    let mine = if cfg!(target_os = "macos") { "Super+Alt+Shift+1" } else { "Control+Alt+Shift+1" };
    let s = Settings::from_value(json!({"shortcuts": {"mark": mine, "toggle_captions": "Ctrl+Shift+K"}}));
    assert_eq!(s.shortcuts[&Action::Mark], mine, "the person's own keys stay");
    assert_eq!(s.shortcuts[&Action::SmallWindow], "", "the new action starts cleared");
    assert_eq!(s.shortcuts[&Action::MediumWindow], "CommandOrControl+Alt+Shift+2", "the free ones get their defaults");
    assert_eq!(s.shortcuts[&Action::LargeWindow], "CommandOrControl+Alt+Shift+3");
    assert!(crate::shortcuts::duplicates(&s.shortcuts).is_empty(), "{:?}", crate::shortcuts::duplicates(&s.shortcuts));
    // Saved and read again, it stays as it is: cleared is kept.
    let again = Settings::from_value(serde_json::to_value(&s).unwrap());
    assert_eq!(again.shortcuts, s.shortcuts);
}

#[test]
fn a_cleared_record_now_stays_cleared() {
    let s = Settings::from_value(json!({"shortcuts": {"record_now": ""}}));
    assert_eq!(s.shortcuts[&Action::RecordNow], "");
}

#[test]
fn one_bad_value_costs_only_its_own_key() {
    let s = Settings::from_value(json!({
        "serverUrl": "https://ledger.example.com",
        "autoMode": "sometimes",
        "afterCall": "on_tuesdays",
        "pillPosition": {"x": "left", "y": 3},
        "hideFromSharing": "sometimes"
    }));
    assert_eq!(s.server_url.as_deref(), Some("https://ledger.example.com"));
    assert!(s.auto_mode, "an invalid value falls back to the default");
    assert_eq!(s.after_call, AfterCall::Ask);
    assert_eq!(s.pill_position, None);
    assert_eq!(s.hide_from_sharing, ShareHiding::All, "an unknown choice is the default");
}

#[test]
fn show_during_screen_share_from_v1_8_keeps_echoledger_visible_in_shares() {
    // v1.8 "Show during screen share" on: the floating windows were in shares, and the main window always was.
    let s = Settings::from_value(json!({"serverUrl": "https://ledger.example.com", "contentProtection": false}));
    assert_eq!(s.hide_from_sharing, ShareHiding::Off);
    // The default (hidden captions) moves to the new default: the other floating windows hidden (the card and the
    // captions are hidden whatever this says, and the main window has its own choice).
    assert_eq!(Settings::from_value(json!({"contentProtection": true})).hide_from_sharing, ShareHiding::All);
    assert_eq!(Settings::from_value(json!({"autoMode": true})).hide_from_sharing, ShareHiding::All);
    // Once the new setting is in the file, the old key no longer counts.
    assert_eq!(Settings::from_value(json!({"contentProtection": false, "hideFromSharing": "floating"})).hide_from_sharing, ShareHiding::Floating);
    let saved = serde_json::to_value(&s).unwrap();
    assert!(saved.get("contentProtection").is_none(), "the old key is not written again");
    assert_eq!(saved["hideFromSharing"], "off");
}

#[test]
fn defaults_show_the_main_window_and_hide_the_card_and_the_captions() {
    let s = Settings::default();
    assert_eq!(s.main_share_hide, None, "the main window is shown in screen shares");
    assert!(!s.share_notice, "a new install has nothing to be told");
    let fresh = Settings::from_value(json!({}));
    assert!(fresh.main_share_hide.is_none() && !fresh.share_notice);
    // The card's and the captions' choice is never kept in the file: it lasts until that window closes, and every start
    // begins hidden (privacy::Privacy::shown_in_shares).
    let saved = serde_json::to_value(&s).unwrap();
    assert!(saved.get("showCardInShares").is_none() && saved.get("showCaptionsInShares").is_none());
}

#[test]
fn the_old_share_setting_migrates_to_main_shown_and_card_and_captions_hidden() {
    // The table: "all", "floating" and "off" (and v1.8's key) all become the main window shown; the card and the captions
    // are hidden after every migration, and the person is told once.
    let table = [
        json!({"serverUrl": "https://ledger.example.com", "hideFromSharing": "all"}),
        json!({"serverUrl": "https://ledger.example.com", "hideFromSharing": "floating"}),
        json!({"serverUrl": "https://ledger.example.com", "hideFromSharing": "off"}),
        json!({"serverUrl": "https://ledger.example.com", "contentProtection": false}),
        json!({"serverUrl": "https://ledger.example.com", "contentProtection": true}),
        // Even a file that somehow carries a hide or a shown card without the new switches: a migration never shows them.
        json!({"hideFromSharing": "off", "showCaptionsInShares": true, "mainShareHide": {"until": {"kind": "until_off"}, "sinceMs": 1}}),
    ];
    for file in table {
        let s = Settings::from_value(file.clone());
        assert_eq!(s.main_share_hide, None, "{file}: the main window is shown");
        assert!(s.share_notice, "{file}: told once");
    }
    // The other floating windows keep what the person had.
    assert_eq!(Settings::from_value(json!({"hideFromSharing": "off"})).hide_from_sharing, ShareHiding::Off);
    assert_eq!(Settings::from_value(json!({"hideFromSharing": "floating"})).hide_from_sharing, ShareHiding::Floating);
    // Once saved by this version, nothing migrates again: the person's own choices are kept, the notice stays answered.
    let dir = dir();
    let path = dir.path().join("settings.json");
    let mut s = Settings::from_value(json!({"hideFromSharing": "all"}));
    s.share_notice = false;
    s.main_share_hide = Some(crate::privacy::share::MainHide { until: crate::privacy::share::HideUntil::UntilOff, since_ms: 5 });
    s.save(&path).unwrap();
    let again = Settings::load(&path);
    assert!(!again.share_notice, "shown once, remembered");
    assert_eq!(again.main_share_hide, s.main_share_hide);
}

#[test]
fn hidden_from_screen_shares_until_i_quit_lasts_the_run_and_the_next_launch_starts_shown() {
    use crate::privacy::share::{HideFor, HideUntil, MainHideTimer, hide_until, main_hidden};
    let now = chrono::Local::now();
    let hide = hide_until(HideFor::UntilQuit, now, false).unwrap();
    assert_eq!(hide.until, HideUntil::UntilQuit);
    // While EchoLedger runs: hidden, and nothing ends it by itself (a week later, no call) until Stop Hiding clears it.
    let mut timer = MainHideTimer::default();
    for later in [0, 60_000, 7 * 24 * 60 * 60_000] {
        assert!(main_hidden(Some(&hide), now.timestamp_millis() + later));
        assert!(!timer.tick(Some(&hide), now.timestamp_millis() + later, false));
    }
    assert!(!main_hidden(None, now.timestamp_millis()), "Stop Hiding: shown");
    // Quit, then launch again: the settings file still says it, but the new run starts shown.
    let dir = dir();
    let path = dir.path().join("settings.json");
    let mut s = Settings { main_share_hide: Some(hide), ..Settings::default() };
    s.save(&path).unwrap();
    let relaunched = Settings::load(&path);
    assert_eq!(relaunched.main_share_hide, None);
    assert!(!main_hidden(relaunched.main_share_hide.as_ref(), now.timestamp_millis()));
    // The tray's "until I turn it off" is kept as before.
    s.main_share_hide = Some(hide_until(HideFor::UntilOff, now, false).unwrap());
    s.save(&path).unwrap();
    assert_eq!(Settings::load(&path).main_share_hide.map(|h| h.until), Some(HideUntil::UntilOff));
    // Its words, and the menu bar's Until I Quit is this hide.
    assert_eq!(crate::privacy::share::until_words(&hide, now), "until you quit EchoLedger");
    assert_eq!(crate::native_menu::core_step("live.hideUntilQuit"), Some(crate::native_menu::CoreStep::HideFromShares(HideFor::UntilQuit)));
}

#[test]
fn the_hide_all_shortcut_is_added_to_an_older_file() {
    let s = Settings::from_value(json!({"shortcuts": {"toggle_captions": "CommandOrControl+Shift+Space"}}));
    assert_eq!(s.shortcuts.get(&Action::HideAll).map(String::as_str), Some("CommandOrControl+Alt+Shift+P"));
    let cleared = Settings::from_value(json!({"shortcuts": {"hide_all": ""}}));
    assert_eq!(cleared.shortcuts.get(&Action::HideAll).map(String::as_str), Some(""), "a cleared one stays cleared");
}

#[test]
fn slides_are_captured_automatically_for_every_app_until_turned_off_for_one() {
    assert!(Settings::default().screen_auto_off.is_empty());
    let s = Settings::from_value(json!({"screenAutoOff": ["zoom"]}));
    assert_eq!(s.screen_auto_off, ["zoom"]);
    let wrong = Settings::from_value(json!({"screenAutoOff": "zoom"}));
    assert!(wrong.screen_auto_off.is_empty(), "a value of the wrong type keeps the default");
}

#[test]
fn caption_lines_other_than_two_three_or_five_load_as_three() {
    for (stored, expected) in [
        (json!(2), 2),
        (json!(3), 3),
        (json!(5), 5),
        (json!(4), 3),
        (json!(0), 3),
        (json!(300), 3),
        (json!(-2), 3),
        (json!("5"), 3),
        (json!(null), 3),
    ] {
        let s = Settings::from_value(json!({"captionLines": stored.clone(), "autoMode": false}));
        assert_eq!(s.caption_lines, expected, "{stored}");
        assert!(!s.auto_mode, "{stored}: the rest of the file is kept");
    }
    assert_eq!(caption_lines_or_default(Some(5)), 5);
    assert_eq!(caption_lines_or_default(Some(6)), 3);
    assert_eq!(caption_lines_or_default(None), 3);
}

#[test]
fn site_rules_that_do_not_parse_are_dropped_one_by_one() {
    let good = json!({"id": "6f1c2d3e-4b5a-4c7d-8e9f-0a1b2c3d4e5f", "app": "never", "host": "notes.example.test",
        "titlePrefix": null, "titleContains": null, "titleEquals": null, "priority": 100, "enabled": true});
    let s = Settings::from_value(json!({
        "serverUrl": "https://ledger.example.com",
        "siteRules": [good.clone(), {"id": "x", "app": "zoom"}, "garbage", {"id": "y", "app": "zoom", "host": null,
            "titlePrefix": null, "titleContains": null, "titleEquals": null, "priority": 900, "enabled": true}]
    }));
    assert_eq!(s.site_rules.len(), 1);
    // A rule written before rules had a label reads as it was, with none.
    let mut written = good.clone();
    written["label"] = serde_json::Value::Null;
    assert_eq!(serde_json::to_value(&s.site_rules[0]).unwrap(), written);
    assert_eq!(s.server_url.as_deref(), Some("https://ledger.example.com"));
    assert!(Settings::from_value(json!({"siteRules": {"not": "a list"}})).site_rules.is_empty());
}

#[test]
fn a_settings_file_from_version_one_loads_with_the_new_defaults() {
    let d = dir();
    let path = d.path().join("settings.json");
    std::fs::write(
        &path,
        r#"{"serverUrl": "https://ledger.example.com", "pins": [], "deviceId": "01JB8Q3R0Z5V1K7M9N2P4S6T8W",
            "deviceName": "Office", "shortcuts": {"toggle_captions": "CommandOrControl+Shift+Space"},
            "captionsOnRecord": true, "autoMode": true, "contentProtection": true, "overlayCorner": "top_right",
            "autostart": false, "dictationOutput": "type", "clientId": null, "consentAcknowledged": true}"#,
    )
    .unwrap();
    let s = Settings::load(&path);
    assert_eq!(s.device_name.as_deref(), Some("Office"));
    assert_eq!(s.overlay_corner, Corner::TopRight);
    assert_eq!(
        (s.after_call, s.caption_lines, s.pill_position),
        (AfterCall::Ask, 3, None)
    );
}

#[test]
fn a_file_from_before_after_call_loads_as_ask_whatever_it_asked_before() {
    // Contract 1.8.0-e: permission first, so every older file becomes Ask. The old keys still read cleanly.
    let d = dir();
    let path = d.path().join("settings.json");
    for (ask, timeout) in [("always", "wait"), ("auto_only", "discard"), ("never", "keep"), ("sometimes", "later")] {
        std::fs::write(
            &path,
            format!(r#"{{"serverUrl": "https://ledger.example.com", "deviceId": "01JB8Q3R0Z5V1K7M9N2P4S6T8W", "askBeforeSaving": "{ask}", "decisionTimeout": "{timeout}", "autoMode": false}}"#),
        )
        .unwrap();
        let s = Settings::load(&path);
        assert_eq!(s.after_call, AfterCall::Ask, "{ask} + {timeout}");
        assert_eq!(s.server_url.as_deref(), Some("https://ledger.example.com"), "the pairing is kept");
        assert!(!s.auto_mode, "the other settings are kept");
    }
    let s = Settings::load(&path);
    s.save(&path).unwrap();
    let written: Value = serde_json::from_slice(&std::fs::read(&path).unwrap()).unwrap();
    assert_eq!(written["afterCall"], "ask");
    assert!(written.get("askBeforeSaving").is_none() && written.get("decisionTimeout").is_none(), "the next save drops the old keys");
}

#[test]
fn skip_calls_shorter_than_takes_only_the_offered_choices() {
    for (stored, loaded) in [(json!(0), 0), (json!(5), 5), (json!(20), 20), (json!(30), 30), (json!(7), 10), (json!(-5), 10), (json!("10"), 10), (json!(4_294_967_296_u64), 10)] {
        assert_eq!(Settings::from_value(json!({"skipCallsShorterThanS": stored})).skip_calls_shorter_than_s, loaded, "{stored}");
    }
    let s = Settings::from_value(json!({"serverUrl": "https://ledger.example.com", "skipCallsShorterThanS": 99}));
    assert_eq!(s.server_url.as_deref(), Some("https://ledger.example.com"), "a bad value costs only its own key");
    let missing = Settings::from_value(json!({"serverUrl": "https://ledger.example.com"}));
    assert_eq!(missing.skip_calls_shorter_than_s, 10, "a file from before v1.5 skips calls under 10 s");
}

#[test]
fn every_after_a_call_choice_survives_a_save_and_load_and_v1_5_s_choices_become_ask() {
    let d = dir();
    let path = d.path().join("settings.json");
    for (choice, written) in [(AfterCall::Ask, "ask"), (AfterCall::AlwaysTranscribe, "always_transcribe"), (AfterCall::AlwaysAudio, "always_audio")] {
        Settings { after_call: choice, ..Settings::default() }.save(&path).unwrap();
        assert_eq!(Settings::load(&path).after_call, choice);
        let file: Value = serde_json::from_slice(&std::fs::read(&path).unwrap()).unwrap();
        assert_eq!(file["afterCall"], written);
    }
    // v1.5's "Keep automatically" and "Ask me" both migrate to ask (contract 1.8.0-e), and are written back as ask.
    std::fs::write(&path, r#"{"serverUrl": "https://ledger.example.com", "afterCall": "keep"}"#).unwrap();
    let s = Settings::load(&path);
    assert_eq!(s.after_call, AfterCall::Ask);
    assert_eq!(s.server_url.as_deref(), Some("https://ledger.example.com"));
    s.save(&path).unwrap();
    let file: Value = serde_json::from_slice(&std::fs::read(&path).unwrap()).unwrap();
    assert_eq!(file["afterCall"], "ask");
}

#[test]
fn keep_automatically_becoming_ask_me_is_told_once() {
    let d = dir();
    let path = d.path().join("settings.json");
    std::fs::write(&path, r#"{"serverUrl": "https://ledger.example.com", "afterCall": "keep"}"#).unwrap();
    let s = Settings::load(&path);
    assert!(s.after_call_notice, "a person who kept every call is told");
    // Saved as ask: the next start finds the notice, not "keep" again.
    s.save(&path).unwrap();
    let again = Settings::load(&path);
    assert!(again.after_call_notice && again.after_call == AfterCall::Ask);
    // Answered (either way): never again.
    Settings { after_call_notice: false, ..again }.save(&path).unwrap();
    assert!(!Settings::load(&path).after_call_notice);
    for choice in ["ask", "always_transcribe", "always_audio"] {
        assert!(!Settings::from_value(json!({"afterCall": choice})).after_call_notice, "{choice}: nothing changed for them");
    }
    assert!(!Settings::from_value(json!({})).after_call_notice, "a new install has nothing to be told");
    assert!(crate::settings::AFTER_CALL_NOTICE.ends_with("choose Transcribe every call"), "it names the button");
}

#[test]
fn the_pill_position_survives_a_save_and_load_including_negative_coordinates() {
    let d = dir();
    let path = d.path().join("settings.json");
    let s = Settings { pill_position: Some(PillPosition { x: -2_400, y: -300 }), ..Settings::default() };
    s.save(&path).unwrap();
    assert_eq!(Settings::load(&path).pill_position, Some(PillPosition { x: -2_400, y: -300 }));
}

#[test]
fn settings_survive_many_save_load_cycles() {
    let d = dir();
    let path = d.path().join("settings.json");
    let mut s = customised();
    for round in 0..50 {
        s.device_name = Some(format!("device {round}"));
        s.save(&path).unwrap();
        s = Settings::load(&path);
    }
    assert_eq!(s.device_name.as_deref(), Some("device 49"));
    assert_eq!(s.pins.len(), 2);
}

#[test]
fn auto_record_switches_keep_known_apps_with_a_boolean() {
    let s = Settings::from_value(json!({
        "autoRecordApps": {"zoom": false, "whatsapp": true, "skype": false, "google_meet": "no"},
        "autoMode": false
    }));
    assert_eq!(s.auto_record_apps, HashMap::from([("zoom".to_string(), false), ("whatsapp".to_string(), true)]));
    assert!(!s.auto_mode, "the rest of the file is kept");
    assert!(Settings::from_value(json!({"autoRecordApps": ["zoom"]})).auto_record_apps.is_empty());
}

#[test]
fn a_bad_caption_style_value_costs_that_value_only() {
    let s = Settings::from_value(json!({
        "captionStyle": {"size": "huge", "width": "wide", "opacity": 7, "compact": true, "autoHideSeconds": 12,
            "meColor": "green", "clientColor": "#F59E0B"},
        "farSideWarning": false
    }));
    let style = s.caption_style;
    assert_eq!(style.size, CaptionSize::Medium, "unknown size → default");
    assert_eq!(style.width, CaptionWidth::Wide);
    assert_eq!(style.opacity, 85, "out of range → default");
    assert!(style.compact);
    assert_eq!(style.auto_hide_seconds, 0, "not one of 0 / 5 / 10 / 30 → never");
    assert_eq!(style.me_color, None, "not #rrggbb → theme colour");
    assert_eq!(style.client_color.as_deref(), Some("#F59E0B"));
    assert!(!s.far_side_warning);
    assert_eq!(Settings::from_value(json!({"captionStyle": "big"})).caption_style, CaptionStyle::default());
}

#[test]
fn caption_style_problems_name_the_value_to_fix() {
    let ok = CaptionStyle::default();
    assert_eq!(ok.problem(), None);
    assert!(CaptionStyle { opacity: 39, ..ok.clone() }.problem().unwrap().contains("opacity"));
    assert!(CaptionStyle { opacity: 101, ..ok.clone() }.problem().is_some());
    assert!(CaptionStyle { auto_hide_seconds: 7, ..ok.clone() }.problem().unwrap().contains("seconds"));
    assert!(CaptionStyle { client_color: Some("#12345".into()), ..ok.clone() }.problem().unwrap().contains("colour"));
    assert_eq!(CaptionStyle { opacity: 40, auto_hide_seconds: 30, me_color: Some("#ABCDEF".into()), ..ok }.problem(), None);
    assert!(is_hex_colour("#00ff7A") && !is_hex_colour("00ff7A") && !is_hex_colour("#00ff7G"));
}

#[test]
fn the_microphone_choice_is_kept_or_cleared() {
    let s = Settings::from_value(json!({"inputDevice": "usb-mic"}));
    assert_eq!(s.input_device.as_deref(), Some("usb-mic"));
    assert_eq!(Settings::from_value(json!({"inputDevice": null})).input_device, None);
    assert_eq!(Settings::from_value(json!({"inputDevice": 3})).input_device, None);
}

#[test]
fn old_languages_read_as_today_and_have_short_chips() {
    use crate::settings::{language_chip, language_or_none};
    // v1.1 values: the mixed choices and Hindi are Urdu (Urdu always allows English words).
    assert_eq!(language_or_none(Some("ur+en")).as_deref(), Some("ur"));
    assert_eq!(language_or_none(Some("en+ur")).as_deref(), Some("ur"));
    assert_eq!(language_or_none(Some("HI + EN")).as_deref(), Some("ur"));
    assert_eq!(language_or_none(Some("hi")).as_deref(), Some("ur"));
    assert_eq!(language_or_none(Some("en+ar")).as_deref(), Some("ar"));
    assert_eq!(language_or_none(Some("ar-EG")).as_deref(), Some("ar"));
    assert_eq!(language_or_none(Some("fr")).as_deref(), Some("fr"));
    assert_eq!(language_or_none(Some("ja")), None);
    assert_eq!(language_or_none(Some("")), None);
    assert_eq!(language_chip(Some("ur")), "UR");
    assert_eq!(language_chip(Some("en+ur")), "UR");
    assert_eq!(language_chip(Some("de")), "DE");
    assert_eq!(language_chip(None), "Auto");
}

#[test]
fn only_the_offered_languages_are_kept() {
    for (stored, expected) in [
        (json!("ur"), Some("ur")),
        (json!(" HI "), Some("ur")),
        (json!("en+ur"), Some("ur")),
        (json!("ar"), Some("ar")),
        (json!("fr"), Some("fr")),
        (json!("xx"), None),
        (json!(5), None),
        (json!(null), None),
    ] {
        assert_eq!(Settings::from_value(json!({"transcriptionLanguage": stored.clone()})).transcription_language.as_deref(), expected, "{stored}");
    }
}
#[test]
fn dictation_settings_load_tolerantly() {
    let s = Settings::from_value(json!({
        "dictationMode": "shout", "dictationSounds": false,
        "dictationReplacements": [{"from": "asap", "to": "as soon as possible"}, "junk", 5],
        "dictationSnippets": {"not": "a list"}
    }));
    assert_eq!(s.dictation_mode, "toggle");
    assert!(!s.dictation_sounds);
    assert_eq!(s.dictation_replacements.len(), 1);
    assert!(s.dictation_snippets.is_empty());
}

#[test]
fn app_lock_settings_load_tolerantly() {
    let s = Settings::from_value(json!({"appLock": true, "lockAfterMinutes": 15}));
    assert!(s.app_lock);
    assert_eq!(s.lock_after_minutes, 15);
    assert_eq!(Settings::from_value(json!({"lockAfterMinutes": 7})).lock_after_minutes, 5, "not a choice: the default");
    assert_eq!(Settings::from_value(json!({"lockAfterMinutes": "soon"})).lock_after_minutes, 5);
    assert!(!Settings::default().app_lock);
}

#[test]
fn quiet_hours_load_tolerantly() {
    let s = Settings::from_value(json!({"quietHours": true, "quietFrom": "21:45", "quietTo": "25:00"}));
    assert!(s.quiet_hours && s.activity_notifications);
    assert_eq!((s.quiet_from.as_str(), s.quiet_to.as_str()), ("21:45", "07:00"), "an impossible time falls back");
}

#[test]
fn installs_paired_before_the_wizard_count_as_set_up() {
    assert!(Settings::from_value(json!({"deviceId": "01JB8Q3R0Z5V1K7M9N2P4S6T8W"})).onboarding_done);
    assert!(!Settings::from_value(json!({"deviceId": null})).onboarding_done);
    assert!(!Settings::from_value(json!({"deviceId": "01JB8Q3R0Z5V1K7M9N2P4S6T8W", "onboardingDone": false})).onboarding_done, "an explicit value wins");
    assert!(!Settings::default().onboarding_done);
}

#[test]
fn after_each_call_migrates_every_earlier_choice_without_losing_one() {
    // The call choice reads the files people have today: their After a call becomes the same After each call, "Record
    // calls automatically" off reads as Don't record calls, and the choice under it is kept for when calls are recorded
    // again. Nothing is rewritten: the keys stay as they were.
    let cases = [
        (json!({"afterCall": "ask"}), AfterEachCall::Ask),
        (json!({"afterCall": "always_transcribe"}), AfterEachCall::AlwaysTranscribe),
        (json!({"afterCall": "always_audio"}), AfterEachCall::AlwaysAudio),
        (json!({"afterCall": "keep"}), AfterEachCall::Ask),
        (json!({"askBeforeSaving": "never", "decisionTimeout": "keep"}), AfterEachCall::Ask),
        (json!({}), AfterEachCall::Ask),
        (json!({"autoMode": false, "afterCall": "always_audio"}), AfterEachCall::Off),
    ];
    for (file, want) in cases {
        let s = Settings::from_value(file.clone());
        assert_eq!(s.after_each_call(), want, "{file}");
        assert_eq!((s.ask_when, s.card_hint_seen, s.card_streak, s.always_offered), (AskWhen::After, false, None, false), "{file}: new keys start at their defaults");
    }
    let mut off = Settings::from_value(json!({"autoMode": false, "afterCall": "always_audio"}));
    assert_eq!(off.after_call, AfterCall::AlwaysAudio, "kept under Don't record calls");
    off.set_after_each_call(AfterEachCall::Off);
    assert_eq!((off.auto_mode, off.after_call), (false, AfterCall::AlwaysAudio));
    off.auto_mode = true; // the tray's "Record calls automatically" turned on again
    assert_eq!(off.after_each_call(), AfterEachCall::AlwaysAudio, "the choice comes back");
    for value in [AfterEachCall::Ask, AfterEachCall::AlwaysTranscribe, AfterEachCall::AlwaysAudio, AfterEachCall::Off] {
        let mut s = Settings { after_call_notice: true, ..Settings::default() };
        s.set_after_each_call(value);
        assert_eq!(s.after_each_call(), value);
        assert!(!s.after_call_notice, "choosing answers the one-time notice");
    }
    // The new keys survive a save; an unknown "When to ask" costs only that key.
    let d = dir();
    let path = d.path().join("settings.json");
    Settings { ask_when: AskWhen::Start, ..Settings::default() }.save(&path).unwrap();
    let file: Value = serde_json::from_slice(&std::fs::read(&path).unwrap()).unwrap();
    assert_eq!(file["askWhen"], "start");
    assert_eq!(Settings::load(&path).ask_when, AskWhen::Start);
    let odd = Settings::from_value(json!({"askWhen": "sometimes", "afterCall": "always_transcribe"}));
    assert_eq!((odd.ask_when, odd.after_call), (AskWhen::After, AfterCall::AlwaysTranscribe));
}

#[test]
fn the_pill_s_place_on_each_display_survives_a_save_and_load() {
    use crate::overlay::geometry::{DisplaySpot, PillPosition};
    let d = dir();
    let path = d.path().join("settings.json");
    let spots = vec![DisplaySpot { display: [1440, 0, 2560, 1415], at: PillPosition { x: 3000, y: 12 } }, DisplaySpot { display: [0, 25, 1440, 830], at: PillPosition { x: 40, y: 33 } }];
    let s = Settings { pill_displays: spots.clone(), ..Settings::default() };
    s.save(&path).unwrap();
    assert_eq!(Settings::load(&path).pill_displays, spots);
    assert!(Settings::default().pill_displays.is_empty(), "none until the pill is moved");
}

#[test]
fn capture_screen_now_moves_to_its_new_keys_once_from_either_version_and_a_key_the_person_chose_stays() {
    let new = if cfg!(target_os = "macos") { "Control+Alt+Super+M" } else { "CommandOrControl+Alt+Shift+M" };
    // A file from before any move, and one from after Stop and save's: both move Capture's old default, once.
    for from in [json!({}), json!({ "shortcutsVersion": 1 })] {
        let mut file = from.clone();
        file["shortcuts"] = json!({ "capture_screen": "CommandOrControl+Alt+S" });
        let moved = Settings::from_value(file);
        assert_eq!(moved.shortcuts[&Action::CaptureScreen], new, "from {from}");
        assert_eq!(moved.shortcuts_version, 2);
    }
    let chosen = Settings::from_value(json!({ "shortcutsVersion": 1, "shortcuts": { "capture_screen": "Control+Alt+Q" } }));
    assert_eq!(chosen.shortcuts[&Action::CaptureScreen], "Control+Alt+Q");
    let back = Settings::from_value(json!({ "shortcutsVersion": 2, "shortcuts": { "capture_screen": "CommandOrControl+Alt+S" } }));
    assert_eq!(back.shortcuts[&Action::CaptureScreen], "CommandOrControl+Alt+S", "set back after the move: never moved again");
    let clash = Settings::from_value(json!({ "shortcutsVersion": 1, "shortcuts": { "capture_screen": "CommandOrControl+Alt+S", "mark": new } }));
    assert_eq!(clash.shortcuts[&Action::CaptureScreen], "CommandOrControl+Alt+S", "never onto keys another action has");
}

#[test]
fn stop_and_save_moves_to_its_new_keys_once_and_a_key_the_person_chose_stays() {
    // The plan's keys for Stop and save from anywhere: ⌃⌥⌘R on a Mac; Ctrl + Alt + Shift + R elsewhere, as before.
    let new = if cfg!(target_os = "macos") { "Control+Alt+Super+R" } else { "CommandOrControl+Alt+Shift+R" };
    assert_eq!(Action::ToggleSaving.default_accelerator(), Some(new));
    // The old default follows, once: the settings remember the move was made.
    let moved = Settings::from_value(json!({ "shortcuts": { "toggle_saving": "CommandOrControl+Alt+Shift+R" } }));
    assert_eq!(moved.shortcuts[&Action::ToggleSaving], new);
    let saved = serde_json::to_value(&moved).unwrap();
    let version = saved["shortcutsVersion"].clone();
    assert!(version.as_u64().is_some_and(|v| v >= 1), "{saved}");
    // A key the person chose stays.
    let chosen = Settings::from_value(json!({ "shortcuts": { "toggle_saving": "Control+Alt+Q" } }));
    assert_eq!(chosen.shortcuts[&Action::ToggleSaving], "Control+Alt+Q");
    // After the move, the old keys are the person's own choice: never moved again.
    let back = Settings::from_value(json!({ "shortcutsVersion": version, "shortcuts": { "toggle_saving": "CommandOrControl+Alt+Shift+R" } }));
    assert_eq!(back.shortcuts[&Action::ToggleSaving], "CommandOrControl+Alt+Shift+R");
    // Never onto keys another action already has (both would fire): left as it was.
    if cfg!(target_os = "macos") {
        let clash = Settings::from_value(json!({ "shortcuts": { "toggle_saving": "CommandOrControl+Alt+Shift+R", "mark": "Control+Alt+Super+R" } }));
        assert_eq!(clash.shortcuts[&Action::ToggleSaving], "CommandOrControl+Alt+Shift+R");
    }
}

#[test]
fn where_the_person_left_the_captions_and_the_card_loads_and_a_broken_place_is_forgotten() {
    let kept = Settings::from_value(json!({"captionPlace": {"x": -1480, "y": 700, "w": 520.0, "h": 96.0}, "assistCardPlace": {"x": 900, "y": 120, "w": 610, "h": 420}, "deviceId": "d1"}));
    assert_eq!(kept.caption_place, Some(crate::overlay::place::WindowPlace { x: -1_480, y: 700, w: 520.0, h: 96.0 }));
    assert_eq!(kept.assist_card_place, Some(crate::overlay::place::WindowPlace { x: 900, y: 120, w: 610.0, h: 420.0 }));
    assert_eq!(kept.device_id.as_deref(), Some("d1"));
    // A file from before, or a place that is not one: the window opens by its own rule, and nothing else is lost.
    assert_eq!(Settings::from_value(json!({"deviceId": "d1"})).caption_place, None);
    let broken = Settings::from_value(json!({"captionPlace": {"x": "left"}, "assistCardPlace": 7, "deviceId": "d1"}));
    assert_eq!((broken.caption_place, broken.assist_card_place), (None, None));
    assert_eq!(broken.device_id.as_deref(), Some("d1"));
    // The card after a call the same way: kept over a restart, and a place that is not one is beside the pill again.
    let kept = Settings::from_value(json!({"afterCallPlace": {"x": 1060, "y": 780, "w": 344.0, "h": 96.0}}));
    assert_eq!(kept.after_call_place, Some(crate::overlay::place::WindowPlace { x: 1_060, y: 780, w: 344.0, h: 96.0 }));
    let broken = Settings::from_value(json!({"afterCallPlace": "left", "deviceId": "d1"}));
    assert_eq!((broken.after_call_place, broken.device_id.as_deref()), (None, Some("d1")));
}
