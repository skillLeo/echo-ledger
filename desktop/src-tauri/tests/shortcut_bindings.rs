//! Global shortcut vocabulary, defaults, parsing and duplicate detection.

use std::collections::HashMap;

use desktop_lib::shortcuts::{Action, default_map, duplicates, parse};

fn map(entries: &[(Action, &str)]) -> HashMap<Action, String> {
    entries.iter().map(|(a, s)| (*a, s.to_string())).collect()
}

#[test]
fn the_defaults_are_the_documented_chords() {
    let defaults = default_map();
    assert_eq!(defaults.len(), 13);
    assert_eq!(defaults[&Action::RecordNow], "CommandOrControl+Alt+R");
    // Capture screen now: ⌃⌥⌘M on a Mac, Ctrl + Alt + Shift + M elsewhere (PILL-04; Ctrl / ⌘ + Alt + S before).
    let capture = if cfg!(target_os = "macos") { "Control+Alt+Super+M" } else { "CommandOrControl+Alt+Shift+M" };
    assert_eq!(defaults[&Action::CaptureScreen], capture, "v1.8 P0.1: Capture screen now");
    assert_eq!(defaults[&Action::HideAll], "CommandOrControl+Alt+Shift+P", "v1.8.1: not Hide Others (⌘⌥H)");
    assert_eq!(
        defaults[&Action::ToggleCaptions],
        "CommandOrControl+Shift+Space"
    );
    // Stop and save from anywhere: ⌃⌥⌘R on a Mac (the plan's keys), Ctrl + Alt + Shift + R elsewhere.
    let stop = if cfg!(target_os = "macos") { "Control+Alt+Super+R" } else { "CommandOrControl+Alt+Shift+R" };
    assert_eq!(defaults[&Action::ToggleSaving], stop);
    assert_eq!(defaults[&Action::CopyLast2Min], "CommandOrControl+Alt+Shift+C");
    assert_eq!(defaults[&Action::Dictation], "CommandOrControl+Shift+D");
    assert_eq!(defaults[&Action::Mark], "CommandOrControl+Shift+B");
    // Held only during a call with screen help on (V2.3 plan, item 16): Help me now ⌃⌥H on a Mac and
    // Ctrl + Alt + H elsewhere (not ⌥⌘H, Hide Others); Look at screen ⌃⌥⌘L on a Mac, Ctrl + Alt + Shift + L elsewhere.
    assert_eq!(defaults[&Action::HelpNow], "Control+Alt+H");
    let look = if cfg!(target_os = "macos") { "Control+Alt+Super+L" } else { "CommandOrControl+Alt+Shift+L" };
    assert_eq!(defaults[&Action::LookAtScreen], look);
    // Held only while the captions or the card small by default show (RD-1): Ctrl / ⌘ + Alt + Shift + 1, 2 and 3.
    assert_eq!(defaults[&Action::SmallWindow], "CommandOrControl+Alt+Shift+1");
    assert_eq!(defaults[&Action::MediumWindow], "CommandOrControl+Alt+Shift+2");
    assert_eq!(defaults[&Action::LargeWindow], "CommandOrControl+Alt+Shift+3");
    assert!(
        !defaults.contains_key(&Action::VoiceNote),
        "voice-note capture ships without a default chord"
    );
}

#[test]
fn every_default_chord_parses() {
    for (action, accelerator) in default_map() {
        assert!(parse(&accelerator).is_ok(), "{action:?}: {accelerator}");
    }
}

#[test]
fn the_action_list_is_complete_and_unique() {
    let mut all = Action::ALL.to_vec();
    all.dedup();
    assert_eq!(all.len(), 9);
    let defaults: Vec<Option<&str>> = Action::ALL
        .iter()
        .map(|a| a.default_accelerator())
        .collect();
    assert_eq!(defaults.iter().filter(|d| d.is_some()).count(), 8);
}

#[test]
fn action_names_in_settings_files_and_ipc_are_snake_case() {
    let names: Vec<String> = Action::ALL
        .iter()
        .map(|a| {
            serde_json::to_value(a)
                .unwrap()
                .as_str()
                .unwrap()
                .to_string()
        })
        .collect();
    assert_eq!(
        names,
        [
            "record_now",
            "toggle_captions",
            "toggle_saving",
            "copy_last2_min",
            "dictation",
            "voice_note",
            "mark",
            "hide_all",
            "capture_screen"
        ]
    );
    for action in Action::ALL {
        let back: Action = serde_json::from_value(serde_json::to_value(action).unwrap()).unwrap();
        assert_eq!(back, action);
    }
    assert!(serde_json::from_value::<Action>(serde_json::json!("launch_rockets")).is_err());
}

#[test]
fn the_names_match_the_typescript_union() {
    let ts = std::fs::read_to_string(
        std::path::Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("..")
            .join("src")
            .join("lib")
            .join("ipc.ts"),
    )
    .expect("ipc.ts");
    let line = ts
        .lines()
        .find(|l| l.contains("type ShortcutAction"))
        .expect("ShortcutAction in ipc.ts");
    for action in Action::ALL {
        let name = serde_json::to_value(action).unwrap();
        let name = name.as_str().unwrap();
        assert!(
            line.contains(&format!("\"{name}\"")),
            "`{name}` missing from: {line}"
        );
    }
}

#[test]
fn accelerator_spellings_that_the_settings_screen_can_produce_parse() {
    for accelerator in [
        "Ctrl+Shift+K",
        "Control+Alt+F5",
        "Alt+Space",
        "CommandOrControl+Shift+Space",
        "Shift+F12",
        "ctrl+shift+k",
        "CmdOrCtrl+Alt+9",
    ] {
        assert!(parse(accelerator).is_ok(), "{accelerator}");
    }
}

#[test]
fn nonsense_accelerators_are_rejected_with_a_readable_message() {
    for accelerator in [
        "",
        "+",
        "Ctrl+",
        "Ctrl+Shift",
        "Banana+K",
        "Ctrl+Shift+K+L",
        "definitely not a shortcut",
    ] {
        let err = parse(accelerator).expect_err(accelerator);
        assert!(err.contains("Invalid shortcut"), "{err}");
    }
}

#[test]
fn identical_accelerators_are_reported_once_for_the_later_action() {
    let found = duplicates(&map(&[
        (Action::ToggleCaptions, "Ctrl+Shift+X"),
        (Action::Dictation, "Ctrl+Shift+X"),
    ]));
    assert_eq!(found, vec![Action::Dictation]);
}

#[test]
fn different_spellings_of_the_same_chord_are_still_duplicates() {
    let found = duplicates(&map(&[
        (Action::ToggleCaptions, "Ctrl+Shift+X"),
        (Action::ToggleSaving, "Control+Shift+X"),
        (Action::Dictation, "shift+ctrl+x"),
    ]));
    assert_eq!(found, vec![Action::ToggleSaving, Action::Dictation]);
}

#[cfg(windows)]
#[test]
fn command_or_control_is_control_on_windows() {
    let found = duplicates(&map(&[
        (Action::ToggleCaptions, "CommandOrControl+Shift+X"),
        (Action::Dictation, "Ctrl+Shift+X"),
    ]));
    assert_eq!(found, vec![Action::Dictation]);
}

#[test]
fn invalid_and_missing_entries_never_count_as_duplicates() {
    assert!(
        duplicates(&map(&[
            (Action::ToggleCaptions, "nonsense"),
            (Action::Dictation, "nonsense")
        ]))
        .is_empty()
    );
    assert!(
        duplicates(&map(&[
            (Action::ToggleCaptions, ""),
            (Action::Dictation, "")
        ]))
        .is_empty()
    );
    assert!(duplicates(&HashMap::new()).is_empty());
    assert!(duplicates(&default_map()).is_empty());
}

#[test]
fn the_same_chord_on_different_keys_is_not_a_duplicate() {
    assert!(
        duplicates(&map(&[
            (Action::ToggleCaptions, "Ctrl+Shift+X"),
            (Action::Dictation, "Ctrl+Alt+X"),
            (Action::VoiceNote, "Ctrl+Shift+Y")
        ]))
        .is_empty()
    );
}
