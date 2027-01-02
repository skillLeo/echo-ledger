//! `update_settings` patches as the UI sends them (camelCase JSON, only the keys that change).

use serde_json::json;

use super::*;
use crate::settings::AfterCall;

fn patch(value: serde_json::Value) -> SettingsPatch {
    serde_json::from_value(value).expect("the UI's patch shape")
}

fn with_client() -> Settings {
    Settings { client_id: Some("01JB8Q4C1D2E3F4G5H6J7K8M9N".into()), ..Settings::default() }
}

#[test]
fn a_patch_without_client_id_keeps_the_selected_client() {
    let mut s = with_client();
    patch(json!({"autoMode": false})).apply(&mut s);
    assert_eq!(s.client_id.as_deref(), Some("01JB8Q4C1D2E3F4G5H6J7K8M9N"));
    assert!(!s.auto_mode);
}

#[test]
fn a_corner_picked_in_settings_forgets_where_the_captions_were_left_beside_the_pill() {
    // PILL-06: the corner is where they sit with the pill hidden, and with it on the screen they go back into its stack.
    let left = Settings { caption_offset: Some(crate::overlay::geometry::PillPosition { x: 40, y: 120 }), ..Settings::default() };
    let mut s = left.clone();
    patch(json!({"overlayCorner": "top_left"})).apply(&mut s);
    assert_eq!(s.caption_offset, None);
    assert_eq!(s.overlay_corner, crate::overlay::geometry::Corner::TopLeft);
    let mut s = left.clone();
    patch(json!({"captionLines": 3})).apply(&mut s);
    assert_eq!(s.caption_offset, left.caption_offset, "another caption setting keeps it");
}

#[test]
fn a_null_client_id_clears_the_client() {
    // A6.DU4: "No client" in Settings sends `clientId: null`.
    let mut s = with_client();
    patch(json!({"clientId": null})).apply(&mut s);
    assert_eq!(s.client_id, None);
}

#[test]
fn a_client_id_string_selects_that_client() {
    let mut s = with_client();
    patch(json!({"clientId": "01JB8Q9Z9Z9Z9Z9Z9Z9Z9Z9Z9Z"})).apply(&mut s);
    assert_eq!(s.client_id.as_deref(), Some("01JB8Q9Z9Z9Z9Z9Z9Z9Z9Z9Z9Z"));
    let mut fresh = Settings::default();
    patch(json!({"clientId": "01JB8Q9Z9Z9Z9Z9Z9Z9Z9Z9Z9Z"})).apply(&mut fresh);
    assert_eq!(fresh.client_id.as_deref(), Some("01JB8Q9Z9Z9Z9Z9Z9Z9Z9Z9Z9Z"));
}

#[test]
fn an_empty_patch_changes_nothing() {
    let mut s = with_client();
    patch(json!({})).apply(&mut s);
    assert_eq!(s, with_client());
}

#[test]
fn after_a_call_and_the_caption_lines_are_applied() {
    let mut s = Settings::default();
    patch(json!({"afterCall": "ask", "captionLines": 2})).apply(&mut s);
    assert_eq!((s.after_call, s.caption_lines), (AfterCall::Ask, 2));
    patch(json!({"afterCall": "always_audio"})).apply(&mut s);
    assert_eq!(s.after_call, AfterCall::AlwaysAudio);
    patch(json!({"afterCall": "always_transcribe"})).apply(&mut s);
    assert_eq!(s.after_call, AfterCall::AlwaysTranscribe);
    patch(json!({"afterCall": "keep"})).apply(&mut s);
    assert_eq!(s.after_call, AfterCall::Ask, "v1.5's Keep automatically, from an older window, is permission first");
}

#[test]
fn choosing_after_a_call_answers_its_notice() {
    let mut s = Settings { after_call_notice: true, ..Settings::default() };
    patch(json!({"captionLines": 5})).apply(&mut s);
    assert!(s.after_call_notice, "another setting leaves it");
    patch(json!({"afterCall": "always_audio"})).apply(&mut s);
    assert!(!s.after_call_notice, "the person chose: nothing more to tell");
    let mut same = Settings { after_call_notice: true, ..Settings::default() };
    patch(json!({"afterCall": "ask"})).apply(&mut same);
    assert!(!same.after_call_notice, "choosing Ask me again answers it too");
}

#[test]
fn skip_calls_shorter_than_is_applied_only_for_an_offered_choice() {
    let mut s = Settings::default();
    patch(json!({"skipCallsShorterThanS": 0})).apply(&mut s);
    assert_eq!(s.skip_calls_shorter_than_s, 0, "never");
    patch(json!({"skipCallsShorterThanS": 30})).apply(&mut s);
    assert_eq!(s.skip_calls_shorter_than_s, 30);
    patch(json!({"skipCallsShorterThanS": 12})).apply(&mut s);
    assert_eq!(s.skip_calls_shorter_than_s, 30, "update_settings refuses it; apply never stores it");
}

#[test]
fn a_patch_with_the_keys_from_before_v1_5_changes_nothing_and_is_not_refused() {
    // An exported settings file from v1.4 still carries askBeforeSaving / decisionTimeout.
    let mut s = Settings { after_call: AfterCall::Ask, ..Settings::default() };
    patch(json!({"askBeforeSaving": "never", "decisionTimeout": "discard"})).apply(&mut s);
    assert_eq!(s, Settings { after_call: AfterCall::Ask, ..Settings::default() });
}

#[test]
fn an_unknown_dictation_output_is_ignored() {
    let mut s = Settings::default();
    patch(json!({"dictationOutput": "fax"})).apply(&mut s);
    assert_eq!(s.dictation_output, "type");
    patch(json!({"dictationOutput": "clipboard"})).apply(&mut s);
    assert_eq!(s.dictation_output, "clipboard");
}

#[test]
fn app_switches_merge_and_leave_other_apps_alone() {
    let mut s = Settings { auto_record_apps: HashMap::from([("zoom".to_string(), false)]), ..Settings::default() };
    patch(json!({"autoRecordApps": {"whatsapp": false, "zoom": true}})).apply(&mut s);
    assert_eq!(s.auto_record_apps, HashMap::from([("zoom".to_string(), true), ("whatsapp".to_string(), false)]));
}

#[test]
fn the_caption_style_is_replaced_whole_and_the_microphone_choice_can_be_cleared() {
    let mut s = Settings { input_device: Some("usb-mic".into()), ..Settings::default() };
    patch(json!({"captionStyle": {"size": "small", "opacity": 50}})).apply(&mut s);
    assert_eq!(s.caption_style.size, crate::settings::CaptionSize::Small);
    assert_eq!(s.caption_style.opacity, 50);
    assert_eq!(s.input_device.as_deref(), Some("usb-mic"), "a patch without inputDevice keeps it");
    patch(json!({"inputDevice": null, "farSideWarning": false})).apply(&mut s);
    assert_eq!(s.input_device, None);
    assert!(!s.far_side_warning);
}

#[test]
fn privacy_settings_open_the_right_system_page() {
    assert_eq!(privacy_settings_url("microphone", false), Some("ms-settings:privacy-microphone"));
    assert!(privacy_settings_url("microphone", true).unwrap().contains("Privacy_Microphone"));
    assert_eq!(privacy_settings_url("system_audio", true), Some("x-apple.systempreferences:com.apple.preference.security?Privacy_AudioCapture"));
    assert_eq!(privacy_settings_url("system_audio", false), None, "Windows needs no permission for system audio");
    assert_eq!(privacy_settings_url("camera", true), None);
    // The device check's other two pages, on both systems.
    assert_eq!(privacy_settings_url("sound", true), Some("x-apple.systempreferences:com.apple.Sound-Settings.extension"));
    assert_eq!(privacy_settings_url("software_update", true), Some("x-apple.systempreferences:com.apple.Software-Update-Settings.extension"));
    assert_eq!(privacy_settings_url("sound", false), Some("ms-settings:sound"));
    assert_eq!(privacy_settings_url("software_update", false), Some("ms-settings:windowsupdate"));
    // V23-27's Fix it: the other side of a call is System Audio Recording on a Mac, the sound output on Windows.
    assert_eq!(privacy_settings_url("call_audio", true), privacy_settings_url("system_audio", true));
    assert_eq!(privacy_settings_url("call_audio", false), Some("ms-settings:sound"));
}

#[test]
fn a_search_sends_only_the_filters_that_are_set() {
    let query = SearchQuery { q: "  invoice due ".into(), tag: Some("Budget".into()), source_app: Some(" ".into()), bookmarked: true, page: Some(2), ..SearchQuery::default() };
    assert_eq!(
        query.params(),
        vec![("q".to_string(), "invoice due".to_string()), ("tag".into(), "Budget".into()), ("bookmarked".into(), "1".into()), ("page".into(), "2".into())]
    );
    assert_eq!(SearchQuery { q: "x".into(), page: Some(1), ..SearchQuery::default() }.params().len(), 1, "page 1 is the default");
}

#[test]
fn an_export_never_overwrites_a_file() {
    let dir = tempfile::tempdir().unwrap();
    assert_eq!(export_target(dir.path(), "Call.txt"), dir.path().join("Call.txt"));
    std::fs::write(dir.path().join("Call.txt"), "x").unwrap();
    std::fs::write(dir.path().join("Call (2).txt"), "x").unwrap();
    assert_eq!(export_target(dir.path(), "Call.txt"), dir.path().join("Call (3).txt"));
    std::fs::write(dir.path().join("Notes"), "x").unwrap();
    assert_eq!(export_target(dir.path(), "Notes"), dir.path().join("Notes (2)"));
}

#[test]
fn the_transcription_language_is_set_cleared_or_kept() {
    let mut s = Settings::default();
    patch(json!({"transcriptionLanguage": "EN+UR"})).apply(&mut s);
    assert_eq!(s.transcription_language.as_deref(), Some("ur"), "a v1.1 mixed choice is Urdu");
    patch(json!({"autoMode": true})).apply(&mut s);
    assert_eq!(s.transcription_language.as_deref(), Some("ur"), "a patch without it keeps it");
    patch(json!({"transcriptionLanguage": null})).apply(&mut s);
    assert_eq!(s.transcription_language, None);
}

#[test]
fn dictation_settings_are_saved_cleaned() {
    let mut s = Settings::default();
    patch(json!({
        "dictationMode": "push_to_talk", "dictationCleanup": false,
        "dictationReplacements": [{"from": " asap ", "to": "as soon as possible"}, {"from": "", "to": "x"}],
        "dictationSnippets": [{"trigger": "sig", "text": "Regards"}]
    }))
    .apply(&mut s);
    assert_eq!(s.dictation_mode, "push_to_talk");
    assert!(!s.dictation_cleanup);
    assert_eq!(s.dictation_replacements.len(), 1);
    assert_eq!(s.dictation_replacements[0].from, "asap");
    assert_eq!(s.dictation_snippets[0].trigger, "sig");
    patch(json!({"dictationMode": "whisper"})).apply(&mut s);
    assert_eq!(s.dictation_mode, "push_to_talk", "an unknown mode is ignored");
}

// ---- library organisation (B15) ----

fn object(value: serde_json::Value) -> serde_json::Map<String, serde_json::Value> {
    value.as_object().cloned().unwrap()
}

#[test]
fn only_known_fields_are_sent() {
    let patch = object(json!({"pinned": true, "labels": ["Invoice"], "user_id": 7, "status": "failed"}));
    assert_eq!(serde_json::Value::Object(allowed_patch(&patch, &SESSION_PATCH_KEYS)), json!({"pinned": true, "labels": ["Invoice"]}));
    let client_patch = object(json!({"avatar": "AC", "user_id": 7}));
    assert_eq!(serde_json::Value::Object(allowed_patch(&client_patch, &CLIENT_PATCH_KEYS)), json!({"avatar": "AC"}));
}

#[test]
fn a_client_folder_change_may_switch_its_call_notes() {
    let patch = object(json!({"ai_notes": false, "workspace_id": 3}));
    assert_eq!(serde_json::Value::Object(allowed_patch(&patch, &CLIENT_PATCH_KEYS)), json!({"ai_notes": false}));
}

#[test]
fn bulk_requests_are_checked_first() {
    let ids = vec!["01JB8Q4C1D2E3F4G5H6J7K8M9N".to_string()];
    for action in BULK_ACTIONS {
        let label = matches!(action, "label" | "unlabel").then_some("Q4");
        assert!(check_bulk(&ids, action, label).is_ok(), "{action}");
    }
    assert!(check_bulk(&ids, "explode", None).is_err());
    // Mark as important (UX-22): the server's bulk takes important and unimportant (contract 2.0.0-i).
    for action in ["important", "unimportant"] {
        assert!(check_bulk(&ids, action, None).is_ok(), "{action}");
    }
    assert!(check_bulk(&[], "pin", None).is_err());
    assert!(check_bulk(&vec!["01JB8Q4C1D2E3F4G5H6J7K8M9N".to_string(); 201], "pin", None).is_err());
    assert!(check_bulk(&ids, "label", Some("  ")).is_err());
    assert!(check_bulk(&ids, "unlabel", None).is_err());
}

#[test]
fn app_lock_settings_take_only_the_offered_minutes() {
    let mut s = Settings::default();
    patch(json!({"appLock": true, "lockAfterMinutes": 15})).apply(&mut s);
    assert!(s.app_lock);
    assert_eq!(s.lock_after_minutes, 15);
    patch(json!({"lockAfterMinutes": 7})).apply(&mut s);
    assert_eq!(s.lock_after_minutes, 15, "7 is not offered");
}

// ---- settings export / import (B19) ----

#[test]
fn an_export_leaves_out_the_pairing() {
    let s = Settings {
        server_url: Some("https://ledger.example.com".into()),
        device_id: Some("01JB8Q3R0Z5V1K7M9N2P4S6T8W".into()),
        client_id: Some("01JCLIENT00000000000000000".into()),
        caption_lines: 5,
        ..Settings::default()
    };
    let doc = portable_settings(&s);
    assert_eq!(doc["format"], SETTINGS_FORMAT);
    let settings = doc["settings"].as_object().unwrap();
    for key in NOT_PORTABLE {
        assert!(!settings.contains_key(key), "{key}");
    }
    assert_eq!(settings["captionLines"], 5);
    assert!(settings.contains_key("shortcuts"));
}

#[test]
fn an_import_takes_known_values_and_drops_the_rest() {
    let text = json!({
        "format": SETTINGS_FORMAT, "version": 1,
        "settings": {"captionLines": 2, "dictationMode": "push_to_talk", "serverUrl": "https://evil.example", "futureSetting": {"x": 1},
                     "quietHours": "not a bool", "shortcuts": {"dictation": "CommandOrControl+Alt+K"}}
    }).to_string();
    let (patch, shortcuts) = read_portable(&text).unwrap();
    let mut s = Settings::default();
    patch.apply(&mut s);
    assert_eq!(s.caption_lines, 2);
    assert_eq!(s.dictation_mode, "push_to_talk");
    assert_eq!(s.server_url, None, "the pairing never comes from a file");
    assert!(!s.quiet_hours);
    assert_eq!(shortcuts.unwrap()["dictation"], "CommandOrControl+Alt+K");
}

#[test]
fn an_import_never_acknowledges_the_consent_notice() {
    let text = json!({"format": SETTINGS_FORMAT, "version": 1, "settings": {"consentAcknowledged": true, "captionLines": 3}}).to_string();
    let (patch, _) = read_portable(&text).unwrap();
    let mut s = Settings::default();
    patch.apply(&mut s);
    assert!(!s.consent_acknowledged, "only the person using this install acknowledges the notice");
    assert_eq!(s.caption_lines, 3);
    let own = Settings { consent_acknowledged: true, ..Settings::default() };
    assert!(!portable_settings(&own)["settings"].as_object().unwrap().contains_key("consentAcknowledged"));
}

#[test]
fn only_settings_files_are_imported() {
    for text in ["", "{}", "[1]", r#"{"format":"something-else","settings":{}}"#, r#"{"format":"echoledger-settings"}"#] {
        assert!(read_portable(text).is_err(), "{text}");
    }
}

// ---- client workspaces (v1.4) ----

#[test]
fn memory_lines_need_a_known_kind_and_some_text() {
    for kind in MEMORY_KINDS {
        assert_eq!(check_memory_line(kind, "  Use Stripe \n").unwrap(), "Use Stripe", "{kind}");
    }
    assert!(check_memory_line("idea", "Use Stripe").is_err());
    assert!(check_memory_line("Decision", "Use Stripe").is_err(), "kinds are the server's lower-case names");
    assert!(check_memory_line("decision", " \n\t ").is_err());
    assert!(check_memory_line("decision", &"x".repeat(MAX_MEMORY_CHARS + 1)).is_err());
    assert!(check_memory_line("decision", &"ب".repeat(MAX_MEMORY_CHARS)).is_ok(), "characters are counted, not bytes");
    let patch = object(json!({"text": "Launch on November 15", "pinned": true, "kind": "scope", "source": {"type": "user"}}));
    assert_eq!(serde_json::Value::Object(allowed_patch(&patch, &MEMORY_PATCH_KEYS)), json!({"text": "Launch on November 15", "pinned": true}));
}

#[test]
fn ask_takes_3_to_500_characters_in_english_or_roman_urdu() {
    assert_eq!(check_question("  When do we launch? ", None).unwrap(), ("When do we launch?".to_string(), "en"));
    assert_eq!(check_question("Launch kab hai?", Some("roman_urdu")).unwrap().1, "roman_urdu");
    assert_eq!(check_question("Why?", Some("en")).unwrap().1, "en");
    assert!(check_question("  hi  ", None).is_err());
    assert!(check_question(&"a".repeat(501), None).is_err());
    assert!(check_question(&"ب".repeat(500), None).is_ok(), "characters are counted, not bytes");
    for language in ["ur", "", "EN", "roman urdu", "english"] {
        assert!(check_question("When do we launch?", Some(language)).is_err(), "{language:?}");
    }
    assert_eq!(notes_language(None).unwrap(), None, "notes written again without a choice send no language");
    assert_eq!(notes_language(Some("roman_urdu")).unwrap(), Some("roman_urdu"));
    assert!(notes_language(Some("ur")).is_err());
}

#[test]
fn client_files_are_checked_before_they_are_read() {
    use std::path::Path;
    assert_eq!(check_client_file(Path::new("C:/Acme/scope.pdf"), 182_340).unwrap(), "application/pdf");
    assert_eq!(check_client_file(Path::new("Brief.DOCX"), 1).unwrap(), "application/vnd.openxmlformats-officedocument.wordprocessingml.document");
    assert_eq!(check_client_file(Path::new("rules.txt"), 10).unwrap(), "text/plain");
    assert_eq!(check_client_file(Path::new("notes.md"), 20 * 1024 * 1024).unwrap(), "text/markdown", "20 MB itself is allowed");
    assert_eq!(check_client_file(Path::new("C:/Acme/scan.pdf"), 20 * 1024 * 1024 + 1).unwrap_err().to_string(), "scan.pdf is larger than 20 MB.");
    assert_eq!(check_client_file(Path::new("budget.xlsx"), 10).unwrap(), "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
    assert_eq!(check_client_file(Path::new("IMG_0412.JPG"), 10).unwrap(), "image/jpeg");
    let wrong = check_client_file(Path::new("budget.xls"), 10).unwrap_err().to_string();
    assert!(wrong.starts_with("budget.xls cannot be added."), "{wrong}");
    assert!(check_client_file(Path::new("old.doc"), 10).is_err(), "only Word's .docx is read");
    assert!(check_client_file(Path::new("empty.txt"), 0).is_err());
}

#[test]
fn pasted_instructions_are_trimmed_and_limited() {
    assert_eq!(check_instructions("  Always copy Ali on invoices.\n").unwrap(), "Always copy Ali on invoices.");
    assert!(check_instructions(" \n\t").is_err());
    assert!(check_instructions(&"x".repeat(MAX_INSTRUCTIONS_CHARS)).is_ok());
    assert!(check_instructions(&"x".repeat(MAX_INSTRUCTIONS_CHARS + 1)).is_err());
}

#[test]
fn a_recording_without_notes_reads_as_none() {
    let server = |code: &str| AppError::Server { status: 404, message: "Not found.".into(), code: Some(code.into()), retry_after_secs: None };
    assert_eq!(notes_or_none(Err(server("notes_not_found"))).unwrap(), None);
    assert!(notes_or_none(Err(server("session_not_found"))).is_err(), "a recording that is gone is still an error");
    assert!(notes_or_none(Err(AppError::NotPaired)).is_err());
    assert_eq!(notes_or_none(Ok(json!({"data": {"status": "ready"}}))).unwrap(), Some(json!({"data": {"status": "ready"}})));
}

#[test]
fn a_subfolder_names_its_parent_and_a_top_level_project_sends_the_v1_1_body() {
    assert_eq!(new_client_body(" Acme ", None, Some("AC".into()), None).unwrap(), json!({"name": "Acme", "color": null, "avatar": "AC"}));
    assert_eq!(new_client_body("Invoices", None, None, Some("01JBACME".into())).unwrap(), json!({"name": "Invoices", "color": null, "avatar": null, "parent_id": "01JBACME"}));
    assert_eq!(new_client_body("Invoices", None, None, Some("  ".into())).unwrap().get("parent_id"), None);
    assert_eq!(new_client_body("   ", None, None, None).unwrap_err().to_string(), "Give the project a name.");
}

#[test]
fn a_project_can_be_moved_but_nothing_else_slips_into_the_patch() {
    let patch = json!({"parent_id": null, "name": "Acme", "session_count": 4}).as_object().unwrap().clone();
    let kept = allowed_patch(&patch, &CLIENT_PATCH_KEYS);
    assert_eq!(serde_json::Value::Object(kept), json!({"parent_id": null, "name": "Acme"}));
}

#[test]
fn a_route_an_older_server_lacks_reads_as_none_and_real_refusals_stay_errors() {
    let server = |status: u16, code: Option<&str>| AppError::Server { status, message: "x".into(), code: code.map(String::from), retry_after_secs: None };
    assert_eq!(when_available(Err(server(404, Some("not_found")))).unwrap(), None);
    assert_eq!(when_available(Err(server(404, None))).unwrap(), None);
    assert_eq!(when_available(Err(server(405, Some("method_not_allowed")))).unwrap(), None);
    assert!(when_available(Err(server(404, Some("client_not_found")))).is_err());
    assert!(when_available(Err(server(503, None))).is_err());
    assert_eq!(when_available(Ok(json!({"data": []}))).unwrap(), Some(json!({"data": []})));
}

#[test]
fn only_time_zone_names_go_into_the_views_query() {
    for zone in ["Asia/Karachi", "UTC", "America/Argentina/Buenos_Aires", "Etc/GMT+5"] {
        assert!(is_time_zone(zone), "{zone}");
    }
    for zone in ["", "Asia/Karachi&limit=1", "Europe/Paris?x", &"A".repeat(65)] {
        assert!(!is_time_zone(zone), "{zone}");
    }
}

#[test]
fn a_projects_screens_switch_goes_through_the_patch() {
    let patch = json!({"screens": false, "screen_count": 3}).as_object().unwrap().clone();
    assert_eq!(serde_json::Value::Object(allowed_patch(&patch, &CLIENT_PATCH_KEYS)), json!({"screens": false}));
}

#[test]
fn the_yes_for_a_projects_share_links_goes_through_the_patch() {
    let patch = json!({"link_yes": true, "link_waits": 3}).as_object().unwrap().clone();
    assert_eq!(serde_json::Value::Object(allowed_patch(&patch, &CLIENT_PATCH_KEYS)), json!({"link_yes": true}));
}

#[test]
fn a_projects_keep_forever_switch_goes_through_the_patch() {
    let patch = json!({"keep_forever": true, "session_count": 3}).as_object().unwrap().clone();
    assert_eq!(serde_json::Value::Object(allowed_patch(&patch, &CLIENT_PATCH_KEYS)), json!({"keep_forever": true}));
}

#[test]
fn a_new_project_takes_its_looks_and_nothing_else_from_the_page() {
    let looks = json!({"color_token": "green", "description": "Palm oil imports", "icon": null, "user_id": 7, "parent_id": "elsewhere"}).as_object().unwrap().clone();
    let body = with_looks(new_client_body("Lagos Traders", None, None, None).unwrap(), Some(&looks)).unwrap();
    assert_eq!(body, json!({"name": "Lagos Traders", "color": null, "avatar": null, "color_token": "green", "description": "Palm oil imports", "icon": null}));
    // Without looks (every caller before projects_v2): the body as it was.
    assert_eq!(with_looks(new_client_body("Acme", None, None, None).unwrap(), None).unwrap(), json!({"name": "Acme", "color": null, "avatar": null}));
}

#[test]
fn a_projects_looks_are_names_from_the_contracts_lists_and_a_short_line_or_nothing_is_sent() {
    let looks = |v: serde_json::Value| v.as_object().unwrap().clone();
    // From the lists, or null (back to the default): sent.
    assert!(checked_looks(looks(json!({"icon": "building-store", "color_token": "purple", "description": "A".repeat(140)}))).is_ok());
    assert!(checked_looks(looks(json!({"icon": null, "color_token": null, "description": null, "name": "Acme"}))).is_ok());
    // An Urdu line is counted in characters, not bytes.
    assert!(checked_looks(looks(json!({"description": "ک".repeat(140)}))).is_ok());
    for (bad, said) in [
        (json!({"icon": "../../etc"}), "Choose an icon from the list."),
        (json!({"icon": 7}), "Choose an icon from the list."),
        (json!({"color_token": "violet"}), "Choose one of the colours."),
        (json!({"color_token": "#ff0000"}), "Choose one of the colours."),
        (json!({"description": "A".repeat(141)}), "Use at most 140 characters."),
        (json!({"description": {"text": "x"}}), "Use at most 140 characters."),
    ] {
        assert_eq!(checked_looks(looks(bad.clone())).unwrap_err().to_string(), said, "{bad}");
        // A new project's looks are refused the same way, before anything is sent.
        assert!(with_looks(new_client_body("Acme", None, None, None).unwrap(), Some(&looks(bad))).is_err());
    }
    assert_eq!(PROJECT_ICONS.len(), 30);
    assert_eq!(PROJECT_ICONS.iter().collect::<std::collections::HashSet<_>>().len(), 30);
}

#[test]
fn a_project_id_goes_into_a_path_only_as_the_server_makes_them() {
    assert_eq!(project_id("c-acme_1").unwrap(), "c-acme_1");
    for bad in ["", "..", "../sessions", "c1?archived=0", "c1/archive", "c 1", "c1#x", &"a".repeat(129)] {
        assert!(project_id(bad).is_err(), "{bad}");
    }
}

#[test]
fn a_projects_looks_and_description_go_through_the_patch() {
    // Contract 2.0.0-cd: the redesigned Projects' Settings sets them; the counts the server works out never go back.
    let patch = json!({"icon": "briefcase", "color_token": "teal", "description": "Spare parts shop", "file_count": 2, "last_activity_at": "2026-12-24T10:00:00Z", "color_token_chosen": true})
        .as_object().unwrap().clone();
    assert_eq!(serde_json::Value::Object(allowed_patch(&patch, &CLIENT_PATCH_KEYS)), json!({"icon": "briefcase", "color_token": "teal", "description": "Spare parts shop"}));
    // Back to the defaults: null is sent as null.
    let reset = json!({"icon": null, "color_token": null, "description": null}).as_object().unwrap().clone();
    assert_eq!(serde_json::Value::Object(allowed_patch(&reset, &CLIENT_PATCH_KEYS)), json!({"icon": null, "color_token": null, "description": null}));
}

#[test]
fn the_screen_settings_page_opens_where_each_system_keeps_it() {
    assert_eq!(privacy_settings_url("screen", true), Some("x-apple.systempreferences:com.apple.preference.security?Privacy_ScreenCapture"));
    assert_eq!(privacy_settings_url("screen", false), Some("ms-settings:privacy-graphicscapturewithoutborder"));
}

#[test]
fn the_console_pages_are_the_customer_app_and_the_staff_panel() {
    // v1.6: the console moved its customer pages from /admin to /app; /admin is the staff's panel.
    for page in ["app/workspace", "app/profile", "admin", "downloads", "terms", "privacy", "account/delete", "app/trial"] {
        assert!(SERVER_PAGES.contains(&page), "{page}");
    }
    assert!(!SERVER_PAGES.contains(&"admin/workspace") && !SERVER_PAGES.contains(&"admin/profile"));
    assert!(!SERVER_PAGES.contains(&"app/../admin"), "only the listed pages open");
}

#[test]
fn permissions_status_answers_on_one_thread_and_never_waits_on_itself() {
    // The real path, as the command runs it: one thread reads the system, the memory, and builds the answer. A guard on
    // the permission memory left alive while it was locked again froze the app (every permission read after it waited).
    let dir = tempfile::tempdir().unwrap();
    let state = std::sync::Arc::new(crate::AppState::load(dir.path().to_path_buf(), None));
    // Something remembered, so every field reads the memory.
    state.permission_memory.lock().unwrap().notice = vec![crate::permissions::Kind::Screen];
    for round in 0..2 {
        let (tx, rx) = std::sync::mpsc::channel();
        let reader = state.clone();
        std::thread::spawn(move || {
            let _ = tx.send(permissions_status_of(&reader));
        });
        let status = rx.recv_timeout(std::time::Duration::from_secs(10)).unwrap_or_else(|_| panic!("permissions_status never answered (round {round}): a lock waits on itself"));
        assert_eq!(status.platform, if cfg!(windows) { "windows" } else if cfg!(target_os = "macos") { "macos" } else { "other" });
    }
    // And the memory is free afterwards.
    assert!(state.permission_memory.try_lock().is_ok());
}

#[test]
fn transcribe_selected_and_its_estimate_take_1_to_50_recordings() {
    let ids = |n: usize| (0..n).map(|i| format!("01JB{i:022}")).collect::<Vec<_>>();
    assert!(check_transcribe(&ids(1)).is_ok() && check_transcribe(&ids(50)).is_ok());
    for n in [0, 51] {
        assert_eq!(check_transcribe(&ids(n)).unwrap_err().to_string(), "Choose between 1 and 50 recordings.");
    }
}

#[test]
fn a_recording_s_language_is_one_of_the_keys_its_patch_sends() {
    let mut patch = serde_json::Map::new();
    patch.insert("language".into(), json!("ur"));
    patch.insert("status".into(), json!("completed"));
    let sent = allowed_patch(&patch, &SESSION_PATCH_KEYS);
    assert_eq!(serde_json::Value::Object(sent), json!({"language": "ur"}), "language goes, anything unknown does not");
    assert!(EXPORT_VIEWS.contains(&"roman") && EXPORT_VIEWS.contains(&"arabic") && !EXPORT_VIEWS.contains(&"original"), "the views an export takes");
}

/// The body of `fn name` in `text` (from its line to the next item at the start of a line).
fn body_of<'a>(text: &'a str, name: &str) -> &'a str {
    let start = text.find(name).unwrap_or_else(|| panic!("{name} not found"));
    let rest = &text[start..];
    let end = rest.find("\n}\n").map_or(rest.len(), |e| e + 3);
    &rest[..end]
}

#[test]
fn each_v2_parity_command_calls_its_own_api_method() {
    // A command wired to the wrong route would pass every client test: each one is read here for its own method.
    let source = include_str!("../commands.rs");
    for (command, method) in [
        ("pub async fn sessions_transcribe_estimate(", ".transcribe_estimate(&ids)"),
        ("pub async fn session_transcribe(", ".transcribe_session(&id)"),
        ("pub async fn sessions_transcribe(", ".transcribe_sessions(&ids)"),
        ("pub async fn sessions_export(", ".export_sessions_as(&ids, &format, view.as_deref())"),
        ("pub async fn session_organise(", ".update_session(&id, "),
        ("pub async fn ui_design_set(", ".set_ui_design(design.as_deref())"),
    ] {
        let body = body_of(source, command);
        assert!(body.contains(method), "{command} does not call {method}");
        let others = [".transcribe_estimate(", ".transcribe_session(", ".transcribe_sessions(", ".export_sessions_as(", ".update_session(", ".set_ui_design(", ".set_ui_classic("];
        for other in others.iter().filter(|o| !method.starts_with(**o)) {
            assert!(!body.contains(other), "{command} also calls {other}");
        }
    }
}

#[test]
fn the_design_switch_refuses_an_unknown_design_before_anything_is_sent() {
    assert_eq!(check_design(Some("x")).unwrap_err().to_string(), "That design is not one of the choices.");
    for ok in [Some("v2"), Some("classic"), None] {
        assert!(check_design(ok).is_ok(), "{ok:?}");
    }
    // The check comes first: nothing reaches the server (or even the client) for "x".
    let body = body_of(include_str!("../commands.rs"), "pub async fn ui_design_set(");
    let check = body.find("check_design(design.as_deref())?").expect("ui_design_set checks the design");
    assert!(check < body.find(".api()?").expect("then sends it"), "checked before anything is sent");
}

#[test]
fn a_per_window_share_switch_is_changed_only_by_its_own_window_or_the_main_window() {
    use crate::privacy::share::Pinned;
    let (card, captions, pill) = (crate::privacy::ASSIST, crate::overlay::OVERLAY, crate::overlay::PILL);
    assert_eq!(pinned_for(card, None).unwrap(), Pinned::Card, "the card about itself");
    assert_eq!(pinned_for(captions, None).unwrap(), Pinned::Captions);
    assert_eq!(pinned_for(pill, None).unwrap(), Pinned::Pill, "the pill about itself");
    assert_eq!(pinned_for(card, Some(Pinned::Card)).unwrap(), Pinned::Card);
    assert!(pinned_for(card, Some(Pinned::Captions)).is_err(), "the card never changes the captions");
    assert!(pinned_for(captions, Some(Pinned::Card)).is_err());
    assert!(pinned_for(pill, Some(Pinned::Main)).is_err(), "the pill never changes another window");
    // The main window: its own toggle, and Settings naming any of the four.
    assert_eq!(pinned_for(crate::lifecycle::MAIN, None).unwrap(), Pinned::Main);
    for which in Pinned::ALL {
        assert_eq!(pinned_for(crate::lifecycle::MAIN, Some(which)).unwrap(), which, "Settings names {which:?}");
    }
    for other in [crate::overlay::REVIEW, crate::overlay::DICTATION, crate::translate::WINDOW, crate::privacy::CHECK_TEST] {
        assert!(pinned_for(other, Some(Pinned::Card)).is_err() && pinned_for(other, None).is_err(), "{other}");
    }
}

#[test]
fn settings_has_the_same_toggles_as_the_windows_only_with_ca_privacy_v2() {
    use crate::privacy::share::Pinned;
    let main = crate::lifecycle::MAIN;
    // With the flag, Settings lists all four with the same switches: shown or hidden, from the main window.
    for which in Pinned::ALL {
        for shown in [true, false] {
            assert_eq!(pinned_for_set(main, Some(which), shown, true).unwrap(), which, "{which:?} shown {shown}");
        }
    }
    // Without it, as before: the main window may hide the card or the captions again, never show them.
    for which in [Pinned::Card, Pinned::Captions] {
        assert!(pinned_for_set(main, Some(which), true, false).is_err(), "{which:?}: never shown from the main window");
        assert_eq!(pinned_for_set(main, Some(which), false, false).unwrap(), which);
    }
    for v2 in [false, true] {
        assert_eq!(pinned_for_set(crate::privacy::ASSIST, None, true, v2).unwrap(), Pinned::Card, "the card's own switch");
        assert_eq!(pinned_for_set(crate::overlay::OVERLAY, None, true, v2).unwrap(), Pinned::Captions, "the captions' own switch");
        assert_eq!(pinned_for_set(crate::overlay::PILL, None, false, v2).unwrap(), Pinned::Pill, "the pill's own switch");
        assert!(pinned_for_set(crate::privacy::ASSIST, Some(Pinned::Captions), true, v2).is_err());
    }
    assert!(include_str!("../commands.rs").contains("let which = pinned_for_set(window.label(), which, shown, crate::privacy::privacy_v2(&app))?;"), "the command uses the rule");
}

#[test]
fn only_the_main_window_closes_the_share_notice() {
    let body = body_of(include_str!("../commands.rs"), "pub fn share_notice_dismiss(");
    assert!(body.find("crate::privacy::from_main_window(window.label())?").unwrap() < body.find("dismiss_share_notice").unwrap());
}

#[test]
fn the_share_notice_is_said_once_and_closing_it_remembers() {
    let state = Settings { share_notice: true, ..Settings::default() };
    assert_eq!(state.share_notice.then_some(crate::privacy::share::SHARE_NOTICE), Some("EchoLedger now shows in screen shares unless you hide it."));
    // Closing it, or hiding the main window from its Hide button, clears it in the saved settings.
    let privacy = include_str!("../privacy/mod.rs");
    assert!(body_of(privacy, "pub fn dismiss_share_notice(").contains("update_settings(|s| s.share_notice = false)"));
    assert!(body_of(privacy, "pub fn hide_main(").contains("s.share_notice = false;"));
    assert!(include_str!("../commands.rs").contains("share_notice: settings.share_notice.then_some(crate::privacy::share::SHARE_NOTICE),"));
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("settings.json");
    let mut s = Settings::from_value(json!({"hideFromSharing": "all"}));
    assert!(s.share_notice, "after the update");
    s.share_notice = false;
    s.save(&path).unwrap();
    assert!(!Settings::load(&path).share_notice, "never again");
}

#[test]
fn a_list_name_is_cleaned_as_the_server_cleans_it() {
    assert_eq!(list_name("  Clients   and  Co ").unwrap(), "Clients and Co");
    assert_eq!(list_name("کلائنٹس").unwrap(), "کلائنٹس");
    assert!(list_name("   ").is_err());
    assert_eq!(list_name(&"ب".repeat(40)).unwrap().chars().count(), 40, "40 letters of any script");
    assert!(list_name(&"x".repeat(41)).is_err());
}

#[test]
fn a_label_icon_is_a_name_from_the_shared_list_and_nothing_else_is_sent() {
    for good in ["flame", "clock-hour-4", "brand-whatsapp", "currency-rupee"] {
        assert_eq!(list_icon(good).unwrap(), good);
    }
    for bad in ["", "Flame", "flame icon", "../x", "<svg>", "flame;", &"a".repeat(65)] {
        assert!(list_icon(bad).is_err(), "{bad}");
    }
}

#[test]
fn a_list_patch_sends_only_what_changes_and_an_empty_icon_takes_it_off() {
    let all = list_patch(Some(" Follow  up "), Some("#9159D6"), Some("arrow-back-up")).unwrap();
    assert_eq!(serde_json::Value::Object(all), serde_json::json!({"name": "Follow up", "color": "#9159d6", "icon": "arrow-back-up"}));
    let off = list_patch(None, None, Some("")).unwrap();
    assert_eq!(serde_json::Value::Object(off), serde_json::json!({"icon": null}));
    assert!(list_patch(None, None, None).unwrap().is_empty());
    assert!(list_patch(None, None, Some("not an icon")).is_err());
}

#[test]
fn a_list_colour_is_hash_and_six_hex_digits() {
    assert_eq!(list_colour("#E15F56").unwrap(), "#e15f56");
    for bad in ["red", "#12345", "#1234567", "#GGGGGG", "e15f56"] {
        assert!(list_colour(bad).is_err(), "{bad}");
    }
}

fn server(status: u16, code: Option<&str>, message: &str) -> AppError {
    AppError::Server { status, message: message.into(), code: code.map(String::from), retry_after_secs: None }
}

#[test]
fn a_view_the_server_refuses_for_good_comes_back_as_data() {
    let refused = view_answer(Err(server(422, Some("validation_failed"), "The name is too long."))).unwrap();
    assert_eq!(refused, json!({"refused": {"status": 422, "code": "validation_failed", "message": "The name is too long."}}));
    let full = view_answer(Err(server(422, Some("views_limit"), "You can keep up to 30 views."))).unwrap();
    assert_eq!(full["refused"]["code"], "views_limit");
    let gone = view_answer(Err(server(404, Some("view_not_found"), "No such view."))).unwrap();
    assert_eq!(gone["refused"]["code"], "view_not_found");
    assert_eq!(view_answer(Ok(json!({"data": {"id": "v1"}}))).unwrap(), json!({"data": {"id": "v1"}}));
}

#[test]
fn a_view_change_that_can_wait_stays_an_error() {
    // Busy, held for an update, the server's own trouble, or offline: sent again later.
    for e in [server(429, Some("rate_limited"), ""), server(426, Some("update_required"), ""), server(503, Some("maintenance"), ""),
        server(500, None, "boom"), AppError::Network("offline".into())] {
        assert!(view_answer(Err(e)).is_err());
    }
    // Not about the view: a suspended account, or a captive portal's or a proxy's 4xx without a code.
    for e in [server(403, Some("account_suspended"), "This account is suspended."), server(403, None, "Forbidden"),
        server(407, None, "Proxy Authentication Required"), server(400, None, "<html>Sign in to the Wi-Fi</html>"),
        server(409, Some("conflict"), "")] {
        let status = e.status();
        assert!(view_answer(Err(e)).is_err(), "{status:?}");
    }
    // A server without saved views yet.
    assert!(view_answer(Err(server(404, None, ""))).unwrap_err().to_string().contains("Saved views"));
}

#[test]
fn each_sign_in_has_its_own_id_and_signing_out_forgets_it() {
    let dir = tempfile::tempdir().unwrap();
    let state = crate::AppState::load(dir.path().to_path_buf(), None);
    // Signed out: no id.
    assert_eq!(state.sign_in_id(), None);
    // Signed in: an id, the same for as long as the sign-in lasts.
    *state.token.lock().unwrap() = Some("token-1".into());
    state.note_sign_in("https://ledger.example.test", &[], "dev-1", "Work laptop").unwrap();
    let first = state.sign_in_id().expect("an id while signed in");
    assert_eq!(state.sign_in_id().as_deref(), Some(first.as_str()));
    // Kept with the settings on disk.
    assert_eq!(Settings::load(&dir.path().join("settings.json")).sign_in_id.as_deref(), Some(first.as_str()));
    // Signed out: gone, and the status says none.
    *state.token.lock().unwrap() = None;
    state.note_sign_out().unwrap();
    assert_eq!(state.sign_in_id(), None);
    assert_eq!(state.settings().sign_in_id, None);
    // The next sign-in (the same account or another) has another id.
    *state.token.lock().unwrap() = Some("token-2".into());
    state.note_sign_in("https://ledger.example.test", &[], "dev-2", "Work laptop").unwrap();
    let second = state.sign_in_id().expect("an id again");
    assert_ne!(first, second);
    // Never exported with the settings.
    assert!(portable_settings(&state.settings())["settings"].get("signInId").is_none());
}

#[test]
fn a_new_sign_in_holds_the_queue_lock_from_retiring_the_last_id_until_its_own_is_noted() {
    // Contract 2.0.0-x: call_prefs reads the sign-in id and the token together under queue_lock, so the two always
    // belong to the same sign-in; unpair clears what waits under the same lock.
    let code = include_str!("../commands.rs");
    let adopt = &code[code.find("async fn adopt_registration(").unwrap()..];
    let adopt = &adopt[..adopt.find("\n}\n").unwrap()];
    // The lock of the hand-over (a sign-in cut short is finished under an earlier one, before the keychain).
    let handed = adopt.find("let handed: Result<(), (AppError, bool)> = {").expect("the hand-over");
    let lock = handed + adopt[handed..].find("let _guard = state.queue_lock.lock()").expect("the lock");
    let block_end = lock + adopt[lock..].find("\n    };\n").expect("its block");
    let at = |needle: &str| adopt.find(needle).unwrap_or_else(|| panic!("{needle}"));
    let (save, retire, token, noted) = (at("state.token_store.save(&registered.token)"), at("crate::call_prefs::retire_waiting(&state);"), at("*state.token.lock().unwrap() = Some(registered.token);"), at("state.note_sign_in(api.base_url()"));
    // The new id is kept (it replaces the last one's) before the queue is handed over; what the last sign-in left
    // waiting goes once that is done, just before the token in memory changes.
    assert!(lock < noted && noted < retire && retire < token && token < block_end, "the token in memory and the id under the lock");
    // The keychain before the lock (it may be slow, or ask the person); a refusal changes nothing.
    assert!(save < lock, "the keychain outside the lock");
    let unpair = &code[code.find("pub async fn unpair(").unwrap()..];
    assert!(unpair[..unpair.find("\n}\n").unwrap()].contains("crate::call_prefs::forget(&state);"));
}

#[test]
fn a_sign_in_or_sign_out_ends_the_sign_in_before_under_the_queue_lock_and_always_stops_live_translate() {
    // Security review: what was asked for in one sign-in is told from what a later one asks (its number moves on under
    // the queue lock, with the account and the token), its live sessions' usage is stamped as it ends, and Live Translate
    // stops whoever signs in, not only someone else.
    let code = include_str!("../commands.rs");
    let body = |start: &str| {
        let from = &code[code.find(start).unwrap()..];
        from[..from.find("\n}\n").unwrap()].to_string()
    };
    let adopt = body("async fn adopt_registration(");
    let at = |text: &str, needle: &str| text.find(needle).unwrap_or_else(|| panic!("{needle}: {text}"));
    // The lock the hand-over runs under (a sign-in cut short is finished under an earlier one).
    let handed_block = at(&adopt, "let handed: Result<(), (AppError, bool)> = {");
    let lock = handed_block + at(&adopt[handed_block..], "let _guard = state.queue_lock.lock()");
    let (outgoing, stamped, noted, handed, ended, checked, token) = (
        at(&adopt, "let outgoing = state.owner();"),
        at(&adopt, "crate::owner::sign_in_ends(&state.data_dir, outgoing.as_ref())"),
        at(&adopt, "state.note_sign_in(api.base_url(), &final_pins, &registered.device.id, &registered.device.name)"),
        at(&adopt, "crate::owner::hand_over(&state.data_dir, outgoing.as_ref(), &incoming, read)"),
        at(&adopt, "state.end_sign_in(outgoing.clone());"),
        at(&adopt, "state.owner_checked.store(read, std::sync::atomic::Ordering::SeqCst);"),
        at(&adopt, "*state.token.lock().unwrap() = Some(registered.token);"),
    );
    // Every step that can fail (the stamping, the settings, the hand-over) before the sign-in number, the account read
    // or the token in memory changes; the sign-in before ends as the account read before the hand-over.
    assert!(lock < outgoing && outgoing < stamped && stamped < noted && noted < handed && handed < ended && ended < checked && checked < token, "{adopt}");
    assert!(!adopt[lock..ended].contains("eprintln!") && !adopt[lock..ended].contains("?;"), "never only logged, never half done: {adopt}");
    // A failure takes the settings back here and the keychain's token below.
    let failed_here = at(&adopt, "Err(e) => {");
    assert!(handed < failed_here && failed_here < ended && adopt[failed_here..ended].contains("let settings_back = state.restore_sign_in(&before).is_ok();"), "{adopt}");
    assert!(at(&adopt, "let before = state.settings();") < stamped, "{adopt}");
    assert_eq!(adopt.matches("owner_checked.store(").count(), 1, "the account counts as read only once it is handed over: {adopt}");
    let previous = at(&adopt, "TokenBefore::now(&state)");
    let saved = at(&adopt, "state.token_store.save(&registered.token)");
    let failed = at(&adopt, "if let Err((e, settings_back)) = handed {");
    assert!(previous < saved && saved < lock && token < failed, "{adopt}");
    let rolled_back = failed + adopt[failed..].find("roll_back_keychain(&state, previous, settings_back, &signing_in);").expect("the keychain rolled back");
    assert!(rolled_back < failed + adopt[failed..].find("return Err(e);").unwrap(), "{adopt}");
    // The account counts as read only when the server answered (an account, or none).
    assert!(at(&adopt, "let read = account.is_ok();") < at(&adopt, "let incoming = crate::owner::Owner::new("), "{adopt}");
    let stop = at(&adopt, "stop_live_translate(app);");
    assert!(stop > token && !adopt[..stop].trim_end().ends_with('{'), "Live Translate stops after every sign-in: {adopt}");
    assert!(!adopt.contains("if someone_else {\n        stop_live_translate"), "{adopt}");

    let unpair = body("pub async fn unpair(");
    let lock = at(&unpair, "let _guard = state.queue_lock.lock()");
    let (stamped, ended, token, stop) = (
        at(&unpair, "crate::owner::sign_in_ends(&state.data_dir, outgoing.as_ref())"),
        at(&unpair, "state.end_sign_in(outgoing);"),
        at(&unpair, "*state.token.lock().unwrap() = None;"),
        at(&unpair, "stop_live_translate(&app);"),
    );
    assert!(lock < stamped && stamped < ended && ended < token && token < stop, "{unpair}");
    // The second hearing of a call that runs ends with its sign-in: before the token goes, and after every sign-in.
    assert!(at(&unpair, "crate::madad::sign_in_ends();") < at(&unpair, "state.token_store.sign_out("), "{unpair}");
    let hearing = at(&adopt, "crate::madad::sign_in_ends();");
    assert!(hearing > token && !adopt[..hearing].trim_end().ends_with('{'), "{adopt}");
    // A sign-out still clears the token when the stamping fails: the next sign-in stamps again first (above).
    assert!(unpair[stamped..ended].contains("stamped at the next sign-in"), "{unpair}");
}

#[test]
fn a_sign_in_that_could_not_take_over_leaves_the_settings_of_the_sign_in_before() {
    // The new sign-in's server, pins, device and id were kept, then its queue could not be handed over: the sign-in
    // before's come back; a setting changed meanwhile stays.
    let before = Settings {
        server_url: Some("https://ledger.example.test".into()),
        pins: vec!["sha256/BEFORE".into()],
        device_id: Some("D-BEFORE".into()),
        device_name: Some("Mac".into()),
        sign_in_id: Some("S-BEFORE".into()),
        ..Settings::default()
    };
    let mut now = Settings {
        server_url: Some("https://other.example.test".into()),
        pins: vec!["sha256/NEW".into()],
        device_id: Some("D-NEW".into()),
        device_name: Some("Mac 2".into()),
        sign_in_id: Some("S-NEW".into()),
        recording_reminder: !before.recording_reminder,
        ..before.clone()
    };
    now.keep_sign_in_of(&before);
    assert_eq!((now.server_url.as_deref(), now.pins.clone(), now.device_id.as_deref(), now.device_name.as_deref(), now.sign_in_id.as_deref()), (Some("https://ledger.example.test"), vec!["sha256/BEFORE".to_string()], Some("D-BEFORE"), Some("Mac"), Some("S-BEFORE")));
    assert_eq!(now.recording_reminder, !before.recording_reminder, "another setting stays as it is");
    // In the app: every step that can fail is taken back this way, with the keychain's token.
    let lib = include_str!("../lib.rs");
    assert!(lib.contains("let restored = self.update_settings(|s| s.keep_sign_in_of(before));"));
}

#[test]
fn a_sign_in_that_could_not_take_over_gives_the_keychain_back_the_token_before() {
    use crate::net::keychain::{MemoryStore, TokenStore};
    // The new sign-in's token was saved, then its queue could not be handed over: the token before comes back.
    let store = MemoryStore::default();
    store.save("NEW-TOKEN").unwrap();
    restore_token(&store, Some("OLD-TOKEN".into()));
    assert_eq!(store.load().unwrap().as_deref(), Some("OLD-TOKEN"));
    // Nobody was signed in before: the keychain forgets the new one.
    store.save("NEW-TOKEN").unwrap();
    restore_token(&store, None);
    assert_eq!(store.load().unwrap(), None);
}

#[test]
fn the_recording_reminder_is_on_unless_turned_off_and_a_file_from_before_it_reminds() {
    // PR-H07 (the owner's decision): "Remind me" is the default, for a new install and for settings kept before it.
    assert!(Settings::default().recording_reminder);
    let before: Settings = serde_json::from_value(json!({"autoMode": true})).unwrap();
    assert!(before.recording_reminder);
    let mut s = Settings::default();
    patch(json!({"recordingReminder": false})).apply(&mut s);
    assert!(!s.recording_reminder);
    patch(json!({"autoMode": false})).apply(&mut s);
    assert!(!s.recording_reminder, "another setting leaves it");
    patch(json!({"recordingReminder": true})).apply(&mut s);
    assert!(s.recording_reminder);
}

#[test]
fn the_pill_reminds_to_tell_them_only_for_a_call_while_the_reminder_is_on() {
    use crate::audio::RecordingMode;
    assert!(consent_reminder(Some(RecordingMode::Call), true));
    assert!(!consent_reminder(Some(RecordingMode::Call), false));
    for mode in [RecordingMode::MicNote, RecordingMode::VoiceNote] {
        assert!(!consent_reminder(Some(mode), true), "{mode:?}: nobody else is on it");
    }
    assert!(!consent_reminder(None, true), "nothing records");
}

#[test]
fn screen_help_s_looks_at_takes_only_its_four_choices() {
    for choice in crate::settings::SCREEN_HELP_TARGETS {
        let p = patch(json!({"screenHelpTarget": choice}));
        assert_eq!(p.problem(), None);
        let mut s = Settings::default();
        p.apply(&mut s);
        assert_eq!(s.screen_help_target, choice);
    }
    for wrong in ["whole_screen", "", "MINE", "meeting window"] {
        let p = patch(json!({"screenHelpTarget": wrong}));
        assert!(p.problem().is_some(), "{wrong}");
        let mut s = Settings::default();
        p.apply(&mut s);
        assert_eq!(s.screen_help_target, "auto", "{wrong}: never applied");
    }
    assert_eq!(patch(json!({"autoMode": true})).problem(), None);
}

#[test]
fn screen_help_s_settings_never_leave_in_an_export_or_come_in_from_one() {
    let s = Settings { assist_screen_help: true, screen_help_target: "mine".into(), ..Settings::default() };
    let doc = portable_settings(&s);
    for key in crate::call_prefs::DEVICE_ONLY {
        assert!(NOT_PORTABLE.contains(&key), "{key}");
        assert!(!doc["settings"].as_object().unwrap().contains_key(key), "{key}: exported");
    }
    let text = json!({"format": SETTINGS_FORMAT, "version": 1, "settings": {"assistScreenHelp": true, "screenHelpTarget": "mine", "captionLines": 3}}).to_string();
    let (patch, _) = read_portable(&text).unwrap();
    let mut s = Settings::default();
    patch.apply(&mut s);
    assert!(!s.assist_screen_help && s.screen_help_target == "auto", "an imported file never turns screen help on");
    assert_eq!(s.caption_lines, 3);
}

#[test]
fn send_error_reports_never_leaves_in_an_export_or_comes_in_from_one() {
    let s = Settings { error_reports: false, ..Settings::default() };
    assert!(!portable_settings(&s)["settings"].as_object().unwrap().contains_key("errorReports"), "exported");
    let text = json!({"format": SETTINGS_FORMAT, "version": 1, "settings": {"errorReports": true, "captionLines": 3}}).to_string();
    let (patch, _) = read_portable(&text).unwrap();
    let mut here = Settings { error_reports: false, ..Settings::default() };
    patch.apply(&mut here);
    assert!(!here.error_reports, "a file from another computer never turns error reports back on");
    assert_eq!(here.caption_lines, 3);
}

#[test]
fn check_my_setup_stops_when_the_main_window_is_minimised_or_hidden_and_takes_the_core_s_run_numbers() {
    let source = include_str!("../commands.rs");
    let check = body_of(source, "pub async fn assist_setup_check(");
    assert!(check.contains("main_put_away(&emitter)"), "the check looks at the main window as it runs");
    assert!(check.contains("check::stop(Some(run))"), "a put-away window stops this run");
    let put_away = body_of(source, "fn main_put_away(");
    assert!(put_away.contains("is_minimized()") && put_away.contains("is_visible()"), "minimised and hidden both count");
    assert!(put_away.contains("crate::lifecycle::MAIN"), "the main window, not the card");
    assert!(body_of(source, "pub fn assist_setup_check_start(").contains("setup_check::next_run()"), "the start call gives the core's number");
    assert!(!source.contains("fn main_hidden("), "no second main_hidden beside privacy::share::main_hidden");
}

#[test]
fn a_sign_in_ends_the_one_before_and_hands_over_its_queue_all_or_nothing() {
    // The stamping as the sign-in before ends, the settings and the hand-over: when one fails, every queue file is as it
    // was (`owner::all_or_nothing`), so the sign-in before goes on with its own queue.
    let code = include_str!("../commands.rs");
    let adopt = &code[code.find("async fn adopt_registration(").unwrap()..];
    let adopt = &adopt[..adopt.find("\n}\n").unwrap()];
    let at = |needle: &str| adopt.find(needle).unwrap_or_else(|| panic!("{needle}: {adopt}"));
    let whole = at("let taken_over = crate::owner::all_or_nothing(&state.data_dir, || {");
    let closed = whole + adopt[whole..].find("\n        });\n").expect("its end");
    let mut last = whole;
    for step in [
        "crate::owner::note_recording_owners(&paths::recordings(&state.data_dir), &started_here, outgoing.as_ref(), before.sign_in_id.as_deref())",
        "crate::owner::sign_in_ends(&state.data_dir, outgoing.as_ref())",
        "state.note_sign_in(api.base_url()",
        "crate::owner::hand_over(&state.data_dir, outgoing.as_ref(), &incoming, read)",
    ] {
        let step = at(step);
        assert!(last < step && step < closed, "inside, in this order: {adopt}");
        last = step;
    }
    // Every recording the sign-in that ends started (the one running bound to it first, unless it was already: the
    // first stays) gets its account written beside its audio in that same step; whose it is is told as its decision is
    // stored (`owner::recording_owner`), never kept aside here.
    let handed_block = at("let handed: Result<(), (AppError, bool)> = {");
    let lock = handed_block + adopt[handed_block..].find("let _guard = state.queue_lock.lock()").unwrap();
    let ending = at("let ending = state.signed_in_locked();");
    let bound = at("state.recording_sign_ins.bind(&recording.client_ref, ending.clone());");
    let listed = at("let started_here = state.recording_sign_ins.started_in(ending.number);");
    assert!(lock < ending && ending < bound && bound < listed && listed < whole, "{adopt}");
    assert_eq!(adopt.matches("recording_sign_ins").count(), 2, "{adopt}");
    assert!(!adopt.contains("state.recording_owner") && !adopt.contains("keep_recording_owner"), "{adopt}");
    // A sign-out writes them the same way, before its sign-in ends.
    let unpair = &code[code.find("pub async fn unpair(").unwrap()..];
    let unpair = &unpair[..unpair.find("\n}\n").unwrap()];
    let noted = unpair.find("crate::owner::note_recording_owners(&paths::recordings(&state.data_dir), &started_here, outgoing.as_ref(), sign_in_id.as_deref())").expect("at a sign-out too");
    assert!(unpair.find("let _guard = state.queue_lock.lock()").unwrap() < noted && noted < unpair.find("state.end_sign_in(outgoing);").unwrap(), "{unpair}");
}

#[test]
fn a_sign_in_keeps_its_mark_from_before_its_token_until_its_queue_is_handed_over() {
    // Security review: a crash after the keychain has the new token but before the queue is handed over must not send
    // the queue before with that token, nor that token to the server before. A sign-in cut short and not finished yet is
    // finished first, under the queue lock, or the new one is refused. The mark (naming the server) is kept before the
    // token; it goes once account.json names this sign-in (with the marks before it), or when a sign-in that failed has
    // given the keychain its token before back (its own only). The start finishes one still there, or forgets its token.
    let code = include_str!("../commands.rs");
    let adopt = &code[code.find("async fn adopt_registration(").unwrap()..];
    let adopt = &adopt[..adopt.find("\n}\n").unwrap()];
    let at = |needle: &str| adopt.find(needle).unwrap_or_else(|| panic!("{needle}: {adopt}"));
    let lock = at("let _guard = state.queue_lock.lock()");
    let finished = at("if !state.finish_cut_short_locked() {\n            return Err(AppError::msg(LAST_SIGN_IN_UNFINISHED));\n        }");
    let mark = at("let signing_in = crate::owner::begin_sign_in(&state.data_dir, api.base_url(), &final_pins)?;");
    assert!(lock < finished && finished < mark && adopt[finished..mark].contains("\n    };\n"), "under the lock, before the mark: {adopt}");
    let saved = at("if let Err(e) = state.token_store.save(&registered.token) {");
    let refused = at("return Err(AppError::Keychain(e));");
    assert!(mark < saved && saved < refused && adopt[saved..refused].contains("forget_sign_in_mark(&state.data_dir, &signing_in, false);"), "{adopt}");
    let failed = at("if let Err((e, settings_back)) = handed {");
    let restored = at("roll_back_keychain(&state, previous, settings_back, &signing_in);");
    let done = at("    forget_sign_in_mark(&state.data_dir, &signing_in, true);\n    state.cut_short_replaced();\n");
    let let_go = at("    drop(one_at_a_time);\n");
    assert!(failed < restored && restored < done && done < let_go && at("*state.token.lock().unwrap() = Some(registered.token);") < failed, "{adopt}");
    assert_eq!(adopt.matches("forget_sign_in_mark(").count(), 2, "{adopt}");
    // One sign-in at a time, from the token before until its mark is gone (the mark follows the keychain's order).
    let one = at("let one_at_a_time = state.sign_in_lock.lock().await;");
    let previous = at("let previous = {");
    assert!(one < previous && one < lock, "{adopt}");
    // The token before and its sign-in are read under the queue lock, after a sign-in cut short is finished.
    assert!(previous < lock && finished < at("TokenBefore::now(&state)") && at("TokenBefore::now(&state)") < mark, "{adopt}");
    assert_eq!(adopt.matches("drop(one_at_a_time);").count(), 1, "{adopt}");
    assert_eq!(adopt[one..let_go].matches(".await").count(), 1, "nothing else waits while it is held: {adopt}");
    // The rollback: the token before goes back only with settings.json, and the mark only with both.
    let roll = &code[code.find("fn roll_back_keychain(").unwrap()..];
    let roll = &roll[..roll.find("\n}\n").unwrap()];
    let checked = roll.find("let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());\n        before.still_here(state)").expect("looked at under the queue lock");
    let forget = roll.find("if !settings_back || !still_here {\n        if let Err(e) = store.forget() {").expect("settings not back, or signed out since: the keychain forgets");
    let restore = roll.find("if restore_token(store, before.token) {\n        forget_sign_in_mark(&state.data_dir, id, false);").unwrap();
    assert!(checked < forget && forget < roll.find("return;").unwrap() && roll.find("return;").unwrap() < restore, "{roll}");
    assert_eq!(adopt.matches(", true);").count(), 1, "only a sign-in handed over takes the marks before it: {adopt}");
    let lib = include_str!("../lib.rs");
    let load = &lib[lib.find("    fn load(data_dir: PathBuf, keychain: Option<&str>) -> Self {").unwrap()..];
    let found = load.find("let cut_short = Self::finish_cut_short(&data_dir, &mut settings);").expect("the start deals with it");
    assert!(found < load.find("        Self {\n            data_dir,").unwrap(), "before anything starts");
    let read = &lib[lib.find("    pub fn load_token(&self) {").unwrap()..];
    let read = &read[..read.find("\n    }\n").unwrap()];
    let forget = read.find("if *self.lock_cut_short() == owner::CutShort::Forget {").expect("a token to forget");
    assert!(forget < read.find("self.token_store.load()").unwrap() && read[forget..read.find("self.token_store.load()").unwrap()].contains("return;"), "never read: {read}");
}

/// A state signed in with `OLD-TOKEN` (in memory and in the keychain) and a sign-in that began on top of it: the token
/// before as it read it, its mark, and the keychain holding its own token.
fn sign_in_on_top_of(state: &crate::AppState) -> (TokenBefore, String) {
    *state.token.lock().unwrap() = Some("OLD-TOKEN".into());
    state.token_store.save("OLD-TOKEN").unwrap();
    let before = {
        let _guard = state.queue_lock.lock().unwrap();
        TokenBefore::now(state)
    };
    let id = crate::owner::begin_sign_in(&state.data_dir, "https://new.example.test", &[]).unwrap();
    state.token_store.save("NEW-TOKEN").unwrap();
    (before, id)
}

#[test]
fn a_rollback_whose_settings_could_not_be_written_back_never_gives_the_keychain_the_token_before() {
    // Security review: the new sign-in's server is in settings.json, then the hand-over fails and settings.json can't be
    // written back. The token before must never go to the new server at the next start: the keychain forgets it and the
    // mark stays; only with settings.json back does it get the token before, and the mark goes only with both.
    let data = tempfile::tempdir().unwrap();
    let mut state = crate::AppState::load(data.path().to_path_buf(), None);
    let (before, id) = sign_in_on_top_of(&state);
    roll_back_keychain(&state, before, false, &id);
    assert_eq!(state.token_store.load().unwrap(), None, "forgotten, never the token before");
    assert!(crate::owner::sign_in_cut_short(data.path()), "the mark stays for the next start");
    crate::owner::forgotten(data.path()).unwrap();
    let (before, id) = sign_in_on_top_of(&state);
    roll_back_keychain(&state, before, true, &id);
    assert_eq!(state.token_store.load().unwrap().as_deref(), Some("OLD-TOKEN"));
    assert!(!crate::owner::sign_in_cut_short(data.path()), "both back: the mark goes");
    // A keychain that can't take the token before back keeps the mark.
    struct Refusing;
    impl crate::net::keychain::TokenStore for Refusing {
        fn load(&self) -> Result<Option<String>, String> {
            Ok(Some("NEW-TOKEN".into()))
        }
        fn save(&self, _: &str) -> Result<(), String> {
            Err("refused".into())
        }
        fn forget(&self) -> Result<(), String> {
            Err("refused".into())
        }
        fn sign_out(&self, _: Option<crate::sign_outs::Ending>) -> Result<(), String> {
            Err("refused".into())
        }
        fn sign_outs(&self, _: &mut dyn FnMut(&mut Vec<crate::sign_outs::Ending>)) -> Result<Vec<crate::sign_outs::Ending>, String> {
            Err("refused".into())
        }
        fn app_lock(&self) -> Result<Option<crate::lock::AppLock>, String> {
            Err("refused".into())
        }
        fn set_app_lock(&self, _: Option<crate::lock::AppLock>) -> Result<(), String> {
            Err("refused".into())
        }
    }
    state.token_store = Box::new(Refusing);
    let before = TokenBefore::now(&state);
    let id = crate::owner::begin_sign_in(data.path(), "https://new.example.test", &[]).unwrap();
    roll_back_keychain(&state, before, true, &id);
    assert!(crate::owner::sign_in_cut_short(data.path()));
}

#[test]
fn a_sign_out_while_a_sign_in_fails_is_never_undone_by_its_rollback() {
    // Security review: a sign-out forgets the token while a sign-in that is failing still holds the token before. Its
    // rollback must not put that token back in the keychain: this computer stays signed out. A sign-out waits for a
    // sign-in (`sign_in_lock`), and the rollback looks again at the token and the sign-in before it writes.
    let data = tempfile::tempdir().unwrap();
    let state = crate::AppState::load(data.path().to_path_buf(), None);
    let (before, id) = sign_in_on_top_of(&state);
    // The sign-out's own steps, as `unpair` takes them.
    state.token_store.sign_out(crate::sign_outs::of(&state)).unwrap();
    {
        let _guard = state.queue_lock.lock().unwrap();
        state.end_sign_in(state.owner());
        *state.token.lock().unwrap() = None;
    }
    roll_back_keychain(&state, before, true, &id);
    assert_eq!(state.token_store.load().unwrap(), None, "still signed out");
    assert_eq!(*state.token.lock().unwrap(), None);
    // A sign-in in between counts the same: the token before is not this computer's any more.
    crate::owner::forgotten(data.path()).unwrap();
    let (before, id) = sign_in_on_top_of(&state);
    {
        let _guard = state.queue_lock.lock().unwrap();
        state.end_sign_in(state.owner());
    }
    roll_back_keychain(&state, before, true, &id);
    assert_eq!(state.token_store.load().unwrap(), None, "another sign-in's: never the token before");
    // And the sign-out waits for the sign-in lock from before it forgets the token until it is signed out.
    let code = include_str!("../commands.rs");
    let unpair = &code[code.find("pub async fn unpair(").unwrap()..];
    let unpair = &unpair[..unpair.find("\n}\n").unwrap()];
    let at = |needle: &str| unpair.find(needle).unwrap_or_else(|| panic!("{needle}: {unpair}"));
    let one = at("let one_at_a_time = state.sign_in_lock.lock().await;");
    let done = at("    let noted = state.note_sign_out();\n    drop(one_at_a_time);\n");
    assert!(one < at("state.token_store.sign_out(") && at("*state.token.lock().unwrap() = None;") < done, "{unpair}");
    assert_eq!(unpair[one..done].matches(".await").count(), 1, "nothing else waits while it is held: {unpair}");
    assert_eq!(unpair.matches("drop(one_at_a_time);").count(), 1, "{unpair}");
    // A sign-in never signs out on its way (it holds the lock).
    let adopt = &code[code.find("async fn adopt_registration(").unwrap()..];
    assert!(!adopt[..adopt.find("\n}\n").unwrap()].contains("unpair("), "{adopt}");
}

#[test]
fn settings_that_can_not_be_written_back_after_a_failed_sign_in_say_so() {
    let data = tempfile::tempdir().unwrap();
    let state = crate::AppState::load(data.path().to_path_buf(), None);
    let before = state.settings();
    state.note_sign_in("https://new.example.test", &[], "D-NEW", "Mac").unwrap();
    // settings.json can't be written (its next copy is in the way).
    std::fs::create_dir(data.path().join("settings.json.tmp")).unwrap();
    assert!(state.restore_sign_in(&before).is_err());
    assert_eq!(state.settings().server_url, before.server_url, "as it was in memory all the same");
    let kept = crate::settings::Settings::load(&data.path().join("settings.json"));
    assert_eq!(kept.server_url.as_deref(), Some("https://new.example.test"), "still the new server on disk");
    std::fs::remove_dir(data.path().join("settings.json.tmp")).unwrap();
    assert!(state.restore_sign_in(&before).is_ok());
}

#[test]
fn a_quiet_library_check_tells_the_window_only_a_change() {
    // An open page checks the server every 10 s while the window is in front (and when it comes back): with nothing
    // new, the window hears nothing, so the pages that read the server again on library:updated don't each 10 s.
    // Every other sync (startup, an upload that ended, Sync now, an action) tells it as before, changed or not.
    let code = include_str!("../commands.rs");
    let inner = body_of(code, "pub async fn refresh_library_inner(");
    assert!(inner.contains("refresh_library(app, true).await"), "{inner}");
    let sync = body_of(code, "async fn refresh_library(app: &AppHandle, say_unchanged: bool)");
    assert!(sync.contains("if say_unchanged || changed > 0 {\n        let _ = app.emit(\"library:updated\", changed);"), "{sync}");
    assert_eq!(sync.matches("app.emit(\"library:updated\"").count(), 1, "one place tells the window");
    let command = body_of(code, "pub async fn library_refresh(app: AppHandle, quiet: Option<bool>)");
    assert!(command.contains("refresh_library(&app, !quiet.unwrap_or(false)).await?;"), "{command}");
    assert_eq!(code.matches("app.emit(\"library:updated\"").count(), 1, "no sync tells it elsewhere");
}

#[test]
fn archive_and_record_here_check_the_project_id_before_anything_else() {
    let code = include_str!("../commands.rs");
    let body = |head: &str| {
        let from = code.find(head).expect(head);
        &code[from..from + code[from..].find("\n}\n").expect("the end of the function")]
    };
    assert!(body("pub async fn client_archive(").contains("archive_client(project_id(&id)?, archived)"));
    let into = body("pub async fn record_into(");
    assert!(into.find("project_id(&client_id)?;").expect("checked") < into.find("start_log::by(").expect("started"), "{into}");
}

// ---- App lock ------------------------------------------------------------------------------------------------------

/// The next start of EchoLedger on the same computer: the same folder, the same key store.
fn next_start(mut before: crate::AppState) -> crate::AppState {
    let store = std::mem::replace(&mut before.token_store, Box::new(crate::net::keychain::MemoryStore::default()));
    let mut state = crate::AppState::load(before.data_dir.clone(), None);
    state.token_store = store;
    state.load_token();
    state.settle_app_lock();
    state
}

/// Signed in with this token, in the key store and in this run.
fn signed_in(state: &crate::AppState, token: &str) {
    state.token_store.save(token).unwrap();
    *state.token.lock().unwrap() = Some(token.into());
}

/// EchoLedger with the PIN 2468 and its lock on, unlocked by its owner, who is signed in.
fn with_a_lock(dir: &std::path::Path) -> crate::AppState {
    let state = crate::AppState::load(dir.to_path_buf(), None);
    signed_in(&state, "7|eld_A");
    set_pin(&state, "2468").unwrap();
    switch_app_lock(&state, true).unwrap();
    state.update_settings(|s| s.app_lock = true).unwrap();
    state
}

#[test]
fn a_file_that_is_deleted_or_changed_never_opens_a_locked_app() {
    use crate::lock::LockFile;
    type Change = fn(&std::path::Path);
    let changes: [(&str, Change); 5] = [
        ("nothing", |_| ()),
        ("the lock's old file deleted", |dir| drop(std::fs::remove_file(paths::app_lock(dir)))),
        ("\"off\" written into the settings", |dir| {
            let path = dir.join("settings.json");
            let mut settings: serde_json::Value = serde_json::from_slice(&std::fs::read(&path).unwrap()).unwrap();
            assert_eq!(settings["appLock"], true);
            settings["appLock"] = false.into();
            std::fs::write(path, settings.to_string()).unwrap();
        }),
        ("the settings deleted", |dir| std::fs::remove_file(dir.join("settings.json")).unwrap()),
        ("a file with a PIN of their own", |dir| LockFile { pin_hash: Some(crate::lock::hash_pin("0000")) }.save(&paths::app_lock(dir)).unwrap()),
    ];
    for (what, change) in changes {
        let dir = tempfile::tempdir().unwrap();
        let state = with_a_lock(dir.path());
        assert!(!paths::app_lock(dir.path()).exists(), "the PIN is in no file");
        change(dir.path());
        let state = next_start(state);
        assert!(state.lock.is_locked(), "{what}");
        assert!(state.settings().app_lock, "{what}: the settings say it again");
        assert!(check_pin(&state, "0000").is_err(), "{what}");
        check_pin(&state, "2468").unwrap();
        assert!(!paths::app_lock(dir.path()).exists(), "{what}: no file is left that seems to count");
        assert!(next_start(state).lock.is_locked(), "{what}: and after the start after that");
    }
}

#[test]
fn a_lock_from_before_is_taken_into_the_key_store_at_the_first_start() {
    use crate::lock::{AppLock, LockFile};
    for on in [true, false] {
        let dir = tempfile::tempdir().unwrap();
        let hash = crate::lock::hash_pin("1357");
        LockFile { pin_hash: Some(hash.clone()) }.save(&paths::app_lock(dir.path())).unwrap();
        let state = crate::AppState::load(dir.path().to_path_buf(), None);
        signed_in(&state, "7|eld_A");
        state.update_settings(|s| s.app_lock = on).unwrap();
        let state = next_start(state);
        assert_eq!((state.lock.is_locked(), state.settings().app_lock), (on, on));
        assert_eq!(state.token_store.app_lock(), Ok(Some(AppLock { pin_hash: hash, on })));
        assert!(!paths::app_lock(dir.path()).exists());
        check_pin(&state, "1357").unwrap();
    }
    // Nobody who never had a PIN is locked out or signed out, nor who followed our old guide for a forgotten one: it said to
    // delete the PIN's file, and the settings say "on" until today.
    for says_on in [false, true] {
        let dir = tempfile::tempdir().unwrap();
        let state = crate::AppState::load(dir.path().to_path_buf(), None);
        signed_in(&state, "7|eld_A");
        state.update_settings(|s| s.app_lock = says_on).unwrap();
        let state = next_start(state);
        assert!(!state.lock.is_locked() && state.token.lock().unwrap().is_some());
        assert_eq!((state.app_lock(), state.settings().app_lock), (Ok(None), false));
    }
}

#[test]
fn our_own_note_of_a_lock_follows_the_key_store() {
    use crate::lock::AppLock;
    let dir = tempfile::tempdir().unwrap();
    let noted = || paths::app_lock_kept(dir.path()).exists();
    let state = with_a_lock(dir.path());
    assert!(noted());
    assert_eq!(std::fs::read_to_string(paths::app_lock_kept(dir.path())).unwrap(), "{}", "and nothing of it");
    // Deleted by somebody: there again at the next start, and the lock counts all the same.
    std::fs::remove_file(paths::app_lock_kept(dir.path())).unwrap();
    let state = next_start(state);
    assert!(state.lock.is_locked() && noted());
    // Off, with the PIN kept for the next time: nothing is lost when an older version signs in now.
    state.lock.prove(std::time::Instant::now());
    switch_app_lock(&state, false).unwrap();
    assert!(!noted());
    state.token_store.set_app_lock(None).unwrap();
    let state = next_start(state);
    assert!(state.token.lock().unwrap().is_some() && !state.lock.is_locked());
    // Cut short between the key store and the note.
    state.token_store.set_app_lock(Some(AppLock { pin_hash: crate::lock::hash_pin("2468"), on: true })).unwrap();
    let state = next_start(state);
    assert!(state.lock.is_locked() && noted());
    *state.token.lock().unwrap() = None;
    state.forget_app_lock();
    assert!(!noted());
}

#[test]
fn a_change_the_key_store_refuses_notes_no_lock_that_only_the_file_has() {
    use crate::lock::{AppLock, LockFile};
    use crate::net::keychain::{MemoryStore, TokenStore};
    // It gives the sign-in and refuses every PIN: the one of before 2.4.1 counts from its file.
    struct NoLock(MemoryStore);
    impl TokenStore for NoLock {
        fn load(&self) -> Result<Option<String>, String> {
            self.0.load()
        }
        fn save(&self, token: &str) -> Result<(), String> {
            self.0.save(token)
        }
        fn forget(&self) -> Result<(), String> {
            self.0.forget()
        }
        fn sign_out(&self, ending: Option<crate::sign_outs::Ending>) -> Result<(), String> {
            self.0.sign_out(ending)
        }
        fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<crate::sign_outs::Ending>)) -> Result<Vec<crate::sign_outs::Ending>, String> {
            self.0.sign_outs(change)
        }
        fn app_lock(&self) -> Result<Option<AppLock>, String> {
            Ok(None)
        }
        fn set_app_lock(&self, _: Option<AppLock>) -> Result<(), String> {
            Err("busy".into())
        }
    }
    let dir = tempfile::tempdir().unwrap();
    LockFile { pin_hash: Some(crate::lock::hash_pin("2468")) }.save(&paths::app_lock(dir.path())).unwrap();
    let mut state = crate::AppState::load(dir.path().to_path_buf(), None);
    state.token_store = Box::new(NoLock(MemoryStore::default()));
    signed_in(&state, "7|eld_A");
    state.update_settings(|s| s.app_lock = true).unwrap();
    let mut state = next_start(state);
    for change in ["off", "another PIN"] {
        assert!(state.lock.is_locked(), "{change}");
        check_pin(&state, "2468").unwrap();
        state.lock.prove(std::time::Instant::now());
        assert!(if change == "off" { switch_app_lock(&state, false) } else { set_pin(&state, "1357") }.is_err(), "{change}");
        assert!(!paths::app_lock_kept(dir.path()).exists(), "{change}: the key store has none");
        state = next_start(state);
        assert!(state.token.lock().unwrap().is_some(), "{change}: nobody is signed out because the key store was busy");
    }
    // One the key store has stays noted when it refuses the change.
    let dir = tempfile::tempdir().unwrap();
    let mut state = with_a_lock(dir.path());
    state.token_store = Box::new(NoLock(MemoryStore::default()));
    state.lock.prove(std::time::Instant::now());
    assert!(switch_app_lock(&state, false).is_err());
    assert!(paths::app_lock_kept(dir.path()).exists());
}

#[test]
fn a_sign_in_that_came_without_the_lock_is_nobody_s() {
    use crate::net::keychain::TokenStore;
    // A Mac: 2.3.0, 2.3.4 or 2.4.0 signed somebody in while the lock was on. They write their one item anew, without what
    // they do not know. Whoever it was may have turned the lock off there, or set a PIN of their own.
    let dir = tempfile::tempdir().unwrap();
    let state = with_a_lock(dir.path());
    state.token_store.set_app_lock(None).unwrap();
    state.token_store.save("9|eld_of_somebody_else").unwrap();
    state.note_sign_in("https://ledger.example.test", &[], "01JB", "Work laptop").unwrap();
    std::fs::write(paths::library(dir.path()), r#"{"since":"x","items":[{"id":"s1","updated_at":"2026-10-25T10:00:00Z"}]}"#).unwrap();
    state.update_settings(|s| s.app_lock = false).unwrap();
    crate::lock::LockFile { pin_hash: Some(crate::lock::hash_pin("0000")) }.save(&paths::app_lock(dir.path())).unwrap();
    let state = next_start(state);
    assert!(state.token.lock().unwrap().is_none() && state.token_store.load() == Ok(None), "the sign-in page, not their account");
    assert!(!state.lock.is_locked() && !state.settings().app_lock && !paths::library(dir.path()).exists());
    let told = crate::sign_outs::waiting(state.token_store.as_ref(), None, 0);
    assert_eq!(told.iter().map(|e| e.key.as_str()).collect::<Vec<_>>(), ["9|eld_of_somebody_else"], "its server hears of it");
    // The next sign-in stays.
    signed_in(&state, "10|eld_A");
    assert!(next_start(state).token.lock().unwrap().is_some());

    // The key store does not let go of it, or answers only later: shut, and it stays shut.
    struct Keeps(crate::net::keychain::MemoryStore, std::sync::atomic::AtomicBool);
    impl TokenStore for Keeps {
        fn load(&self) -> Result<Option<String>, String> {
            self.0.load()
        }
        fn save(&self, token: &str) -> Result<(), String> {
            self.0.save(token)
        }
        fn forget(&self) -> Result<(), String> {
            Err("busy".into())
        }
        fn sign_out(&self, _: Option<crate::sign_outs::Ending>) -> Result<(), String> {
            Err("busy".into())
        }
        fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<crate::sign_outs::Ending>)) -> Result<Vec<crate::sign_outs::Ending>, String> {
            self.0.sign_outs(change)
        }
        fn app_lock(&self) -> Result<Option<crate::lock::AppLock>, String> {
            if self.1.swap(false, std::sync::atomic::Ordering::SeqCst) { Err("busy".into()) } else { self.0.app_lock() }
        }
        fn set_app_lock(&self, lock: Option<crate::lock::AppLock>) -> Result<(), String> {
            self.0.set_app_lock(lock)
        }
    }
    for answers_late in [false, true] {
        let dir = tempfile::tempdir().unwrap();
        let mut state = crate::AppState::load(dir.path().to_path_buf(), None);
        state.token_store = Box::new(Keeps(crate::net::keychain::MemoryStore::default(), answers_late.into()));
        state.token_store.save("9|eld_of_somebody_else").unwrap();
        std::fs::write(paths::app_lock_kept(dir.path()), "{}").unwrap();
        state.load_token();
        state.settle_app_lock();
        for _ in 0..2 {
            let status = lock_status_of(&state);
            assert_eq!((status.locked, status.has_pin), (true, false), "{answers_late}");
        }
    }
}

#[test]
fn a_lock_without_its_sign_in_never_gets_into_the_next_one() {
    use crate::lock::{AppLock, LockFile};
    let planted = || crate::lock::hash_pin("0000");
    // Somebody took the sign-in with its lock away, or it ended, and a PIN of their own lies there: in a file as versions
    // before 2.4.1 had it, or in the key store.
    type Plant = fn(&crate::AppState, String);
    let ways: [Plant; 2] = [
        |state, pin_hash| LockFile { pin_hash: Some(pin_hash) }.save(&paths::app_lock(&state.data_dir)).unwrap(),
        |state, pin_hash| state.token_store.set_app_lock(Some(AppLock { pin_hash, on: true })).unwrap(),
    ];
    for plant in ways {
        let dir = tempfile::tempdir().unwrap();
        let state = with_a_lock(dir.path());
        state.token_store.forget().unwrap();
        state.token_store.set_app_lock(None).unwrap();
        plant(&state, planted());
        std::fs::write(paths::library(dir.path()), r#"{"since":"x","items":[{"id":"s1","updated_at":"2026-10-25T10:00:00Z"}]}"#).unwrap();
        // Its owner comes back: the sign-in page, and nothing of the lock is left.
        let state = next_start(state);
        assert!(!state.lock.is_locked() && !state.settings().app_lock && !paths::app_lock(dir.path()).exists());
        assert_eq!((state.app_lock(), state.token_store.app_lock()), (Ok(None), Ok(None)));
        assert!(!paths::library(dir.path()).exists() && state.library.try_lock().unwrap().items.is_empty(), "nor the list");
        // They sign in again: no PIN opens that but one they set.
        signed_in(&state, "8|eld_A");
        let state = next_start(state);
        assert!(!state.lock.is_locked() && check_pin(&state, "0000").is_err());
        set_pin(&state, "1357").unwrap();
        switch_app_lock(&state, true).unwrap();
        let state = next_start(state);
        assert!(state.lock.is_locked() && check_pin(&state, "0000").is_err());
        check_pin(&state, "1357").unwrap();
    }
    // The lock goes with every sign-out, once nothing is left of what it hid and the window knows that nobody is signed in,
    // also when the settings can't be written; and with every sign-in over another one, which says so.
    let code = include_str!("../commands.rs");
    let body = |start: &str| {
        let from = &code[code.find(start).unwrap()..];
        from[..from.find("\n}\n").unwrap()].to_string()
    };
    let at = |text: &str, needle: &str| text.find(needle).unwrap_or_else(|| panic!("{needle}: {text}"));
    let unpair = body("pub async fn unpair(");
    let order = [
        "*state.token.lock().unwrap() = None;",
        "let noted = state.note_sign_out();",
        "drop(one_at_a_time);",
        "remove_file(paths::library(&state.data_dir))",
        "*state.library.lock().await = LibraryCache::default();",
        "crate::actions::emit_status(&app);",
        "let _one_at_a_time = state.sign_in_lock.lock().await;\n        end_app_lock(&app);",
        "    noted?;",
    ];
    assert_eq!(unpair.matches('?').count(), 2, "only a key store that keeps the sign-in stops a sign-out: {unpair}");
    assert!(order.map(|step| at(&unpair, step)).is_sorted(), "{unpair}");
    let adopt = body("async fn adopt_registration(");
    let order = [
        "*state.token.lock().unwrap() = Some(registered.token);",
        // The last person's list is empty before the window hears that the lock is open.
        "if !same_person && let Ok(mut library) = state.library.try_lock() {\n        *library = LibraryCache::default();\n    }\n",
        "    let lock_ended = end_app_lock(app);\n    drop(one_at_a_time);",
        "    if lock_ended {\n",
        "app.emit(\"app:toast\", serde_json::json!({\"text\": crate::words::tr(LOCK_ENDED), \"ofSignIn\": true}));",
    ];
    assert!(order.map(|step| at(&adopt, step)).is_sorted(), "{adopt}");
    // The window that starts anew for a sign-in over an account reads that word, and drops every other notice.
    assert!(include_str!("../../../src/lib/notice.ts").contains("payload?.ofSignIn"));
    let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../../src/i18n/ur.json")).unwrap();
    assert!(catalogue.contains_key(LOCK_ENDED));
}

#[test]
fn a_key_store_that_can_not_be_read_leaves_the_lock_as_it_was() {
    use crate::lock::LockFile;
    use crate::net::keychain::TokenStore;
    struct Closed;
    impl TokenStore for Closed {
        fn load(&self) -> Result<Option<String>, String> {
            Err("closed".into())
        }
        fn save(&self, _: &str) -> Result<(), String> {
            Err("closed".into())
        }
        fn forget(&self) -> Result<(), String> {
            Err("closed".into())
        }
        fn sign_out(&self, _: Option<crate::sign_outs::Ending>) -> Result<(), String> {
            Err("closed".into())
        }
        fn sign_outs(&self, _: &mut dyn FnMut(&mut Vec<crate::sign_outs::Ending>)) -> Result<Vec<crate::sign_outs::Ending>, String> {
            Err("closed".into())
        }
        fn app_lock(&self) -> Result<Option<crate::lock::AppLock>, String> {
            Err("closed".into())
        }
        fn set_app_lock(&self, _: Option<crate::lock::AppLock>) -> Result<(), String> {
            Err("closed".into())
        }
    }
    for (on, file) in [(true, true), (true, false), (false, true), (false, false)] {
        let dir = tempfile::tempdir().unwrap();
        if file {
            LockFile { pin_hash: Some(crate::lock::hash_pin("1357")) }.save(&paths::app_lock(dir.path())).unwrap();
        }
        let mut state = crate::AppState::load(dir.path().to_path_buf(), None);
        state.update_settings(|s| s.app_lock = on).unwrap();
        state.token_store = Box::new(Closed);
        let state = next_start(state);
        // Nobody is signed in then: the sign-in page opens, never a lock whose PIN nobody can check.
        assert_eq!((state.lock.is_locked(), state.settings().app_lock), (false, on), "on {on}, file {file}");
        assert!(check_pin(&state, "1357").is_err(), "what a file says does not count");
        assert_eq!(paths::app_lock(dir.path()).exists(), file, "and it waits for a start that can read");
        // Beside a sign-in it is shut, whatever the files say: only the lock could not be read, and somebody may have seen to that.
        *state.token.lock().unwrap() = Some("7|eld_A".into());
        state.settle_app_lock();
        assert!(state.lock.is_locked(), "on {on}, file {file}");
        assert!(check_pin(&state, "1357").is_err());
        // Nothing of the lock changes that the key store did not take, and the way out for who forgot the PIN stands open.
        state.lock.prove(std::time::Instant::now());
        assert!(set_pin(&state, "2468").is_err());
        *state.token.lock().unwrap() = None;
        state.forget_app_lock();
        assert!(!state.lock.is_locked());
    }
}

#[test]
fn a_forgotten_pin_never_leaves_a_sign_in_without_its_lock() {
    use crate::net::keychain::TokenStore;
    // The key store could not be read at the start, and can be now: the sign-in there goes before the lock does.
    let dir = tempfile::tempdir().unwrap();
    let state = with_a_lock(dir.path());
    *state.token.lock().unwrap() = None;
    state.note_sign_in("https://ledger.example.test", &[], "01JB", "Work laptop").unwrap();
    state.forget_app_lock();
    assert_eq!((state.token_store.load(), state.token_store.app_lock()), (Ok(None), Ok(None)));
    let told = crate::sign_outs::waiting(state.token_store.as_ref(), None, 0);
    assert_eq!(told.iter().map(|e| (e.server.as_str(), e.key.as_str())).collect::<Vec<_>>(), [("https://ledger.example.test", "7|eld_A")], "its server hears of it");
    // Not when that key may be another server's (a sign-in a crash cut short): it goes, and no server gets it.
    let dir = tempfile::tempdir().unwrap();
    let state = with_a_lock(dir.path());
    *state.token.lock().unwrap() = None;
    state.note_sign_in("https://ledger.example.test", &[], "01JB", "Work laptop").unwrap();
    *state.cut_short.lock().unwrap() = crate::owner::CutShort::Forget;
    state.forget_app_lock();
    assert_eq!((state.token_store.load(), state.token_store.app_lock()), (Ok(None), Ok(None)));
    assert!(crate::sign_outs::waiting(state.token_store.as_ref(), None, 0).is_empty());
    // Somebody who signed in meanwhile stays signed in, without the lock of before.
    let dir = tempfile::tempdir().unwrap();
    let state = with_a_lock(dir.path());
    signed_in(&state, "9|eld_C");
    state.forget_app_lock();
    assert_eq!((state.token_store.load(), state.token_store.app_lock()), (Ok(Some("9|eld_C".into())), Ok(None)));
    let forgotten = include_str!("../commands.rs").split("pub async fn lock_forgotten(").nth(1).unwrap();
    let order = ["return unpair(app.clone()).await;", "*state.library.lock().await = LibraryCache::default();", "emit_status(&app);", "state.sign_in_lock.lock().await;", "end_app_lock(&app);"]
        .map(|step| forgotten.find(step).expect(step));
    assert!(order.is_sorted(), "{order:?}");
    // It lets go of the sign-in no more: the lock stays with it.
    struct Keeps(crate::net::keychain::MemoryStore);
    impl TokenStore for Keeps {
        fn load(&self) -> Result<Option<String>, String> {
            self.0.load()
        }
        fn save(&self, token: &str) -> Result<(), String> {
            self.0.save(token)
        }
        fn forget(&self) -> Result<(), String> {
            Err("busy".into())
        }
        fn sign_out(&self, _: Option<crate::sign_outs::Ending>) -> Result<(), String> {
            Err("busy".into())
        }
        fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<crate::sign_outs::Ending>)) -> Result<Vec<crate::sign_outs::Ending>, String> {
            self.0.sign_outs(change)
        }
        fn app_lock(&self) -> Result<Option<crate::lock::AppLock>, String> {
            self.0.app_lock()
        }
        fn set_app_lock(&self, lock: Option<crate::lock::AppLock>) -> Result<(), String> {
            self.0.set_app_lock(lock)
        }
    }
    let dir = tempfile::tempdir().unwrap();
    let mut state = crate::AppState::load(dir.path().to_path_buf(), None);
    state.token_store = Box::new(Keeps(crate::net::keychain::MemoryStore::default()));
    signed_in(&state, "7|eld_A");
    set_pin(&state, "2468").unwrap();
    switch_app_lock(&state, true).unwrap();
    *state.token.lock().unwrap() = None;
    state.forget_app_lock();
    assert!(!state.lock.is_locked(), "this run goes to the sign-in page");
    assert!(next_start(state).lock.is_locked(), "the next one is locked beside the sign-in that stayed");
}

#[test]
fn a_person_without_a_lock_is_not_kept_out_by_one_read_that_failed() {
    use crate::net::keychain::{MemoryStore, TokenStore};
    /// The lock can't be read the first time; the sign-in can.
    struct OnceBusy(MemoryStore, std::sync::atomic::AtomicBool);
    impl TokenStore for OnceBusy {
        fn load(&self) -> Result<Option<String>, String> {
            self.0.load()
        }
        fn save(&self, token: &str) -> Result<(), String> {
            self.0.save(token)
        }
        fn forget(&self) -> Result<(), String> {
            self.0.forget()
        }
        fn sign_out(&self, ending: Option<crate::sign_outs::Ending>) -> Result<(), String> {
            self.0.sign_out(ending)
        }
        fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<crate::sign_outs::Ending>)) -> Result<Vec<crate::sign_outs::Ending>, String> {
            self.0.sign_outs(change)
        }
        fn app_lock(&self) -> Result<Option<crate::lock::AppLock>, String> {
            if self.1.swap(false, std::sync::atomic::Ordering::SeqCst) { Err("busy".into()) } else { self.0.app_lock() }
        }
        fn set_app_lock(&self, lock: Option<crate::lock::AppLock>) -> Result<(), String> {
            self.0.set_app_lock(lock)
        }
    }
    // (the lock that is there, whether the sign-in was taken away meanwhile): only a lock that is off, or none, opens it.
    for (lock, taken_away, shut) in [(None, false, false), (Some(false), false, false), (Some(true), false, true), (None, true, true)] {
        let dir = tempfile::tempdir().unwrap();
        let mut state = crate::AppState::load(dir.path().to_path_buf(), None);
        state.token_store = Box::new(OnceBusy(MemoryStore::default(), true.into()));
        state.token_store.save("7|eld_A").unwrap();
        state.token_store.set_app_lock(lock.map(|on| crate::lock::AppLock { pin_hash: crate::lock::hash_pin("2468"), on })).unwrap();
        state.load_token();
        state.settle_app_lock();
        assert!(state.lock.is_locked(), "nobody knows yet");
        if taken_away {
            state.token_store.forget().unwrap();
        }
        // The window asks how it stands, and the key store answers by now.
        let status = lock_status_of(&state);
        assert_eq!((status.locked, status.has_pin, status.enabled), (shut, lock.is_some(), lock == Some(true)), "{lock:?} {taken_away}");
    }
    // The lock of a version before, still in its file: it counts as at any first start, but not beside a sign-in that is gone.
    for (on, taken_away) in [(true, false), (false, false), (true, true)] {
        let dir = tempfile::tempdir().unwrap();
        let mut state = crate::AppState::load(dir.path().to_path_buf(), None);
        state.token_store = Box::new(OnceBusy(MemoryStore::default(), true.into()));
        state.token_store.save("7|eld_A").unwrap();
        state.update_settings(|s| s.app_lock = on).unwrap();
        crate::lock::LockFile { pin_hash: Some(crate::lock::hash_pin("1357")) }.save(&paths::app_lock(dir.path())).unwrap();
        state.load_token();
        state.settle_app_lock();
        if taken_away {
            state.token_store.forget().unwrap();
        }
        let status = lock_status_of(&state);
        assert_eq!((status.locked, status.has_pin, status.enabled), (on, !taken_away, on && !taken_away), "{on} {taken_away}");
        assert_eq!(check_pin(&state, "1357").is_ok(), !taken_away, "{on} {taken_away}");
        assert_eq!(state.token_store.app_lock().unwrap().map(|lock| lock.on), (!taken_away).then_some(on));
        assert_eq!(paths::app_lock(dir.path()).exists(), taken_away);
    }
}

#[test]
fn what_is_changed_outside_while_it_runs_opens_nothing() {
    use crate::lock::LockFile;
    let dir = tempfile::tempdir().unwrap();
    let mut state = with_a_lock(dir.path());
    state.lock.set_locked(true);
    // The items in the system's list are deleted, and a file with a PIN of somebody else's choice lies there.
    state.token_store = Box::new(crate::net::keychain::MemoryStore::default());
    LockFile { pin_hash: Some(crate::lock::hash_pin("0000")) }.save(&paths::app_lock(dir.path())).unwrap();
    assert!(check_pin(&state, "0000").is_err());
    assert!(lock_status_of(&state).has_pin);
    check_pin(&state, "2468").unwrap();
}

#[test]
fn the_lock_goes_off_and_gets_a_new_pin_only_after_the_old_one() {
    use std::time::{Duration, Instant};
    let dir = tempfile::tempdir().unwrap();
    let state = with_a_lock(dir.path());
    let now = Instant::now();
    // Somebody at the open app: refused, and nothing has changed.
    assert_eq!(switch_app_lock(&state, false).unwrap_err().to_string(), PROVE_FIRST);
    assert_eq!(set_pin(&state, "0000").unwrap_err().to_string(), PROVE_FIRST);
    assert!(state.app_lock().unwrap().is_some_and(|lock| lock.on && crate::lock::verify_pin(&lock.pin_hash, "2468")));
    // Its owner: one proof is one change.
    state.lock.prove(now);
    set_pin(&state, "1357").unwrap();
    assert!(switch_app_lock(&state, false).is_err(), "asked again for the next change");
    state.lock.prove(now);
    switch_app_lock(&state, false).unwrap();
    assert!(state.app_lock().unwrap().is_some_and(|lock| !lock.on && crate::lock::verify_pin(&lock.pin_hash, "1357")), "the PIN stays for the next time");
    // Not for an app that was left open since.
    state.lock.prove(now);
    assert!(!state.lock.take_proof(now + Duration::from_secs(120)));
    state.lock.prove(now);
    assert!(state.lock.take_proof(now + Duration::from_secs(119)));
    assert!(!state.lock.take_proof(now));
    state.lock.prove(now);
    state.lock.set_locked(true);
    state.lock.set_locked(false);
    assert!(!state.lock.take_proof(now), "a proof from before it was locked");
    // While the lock is off a PIN is set without the old one, and the lock goes on without a question.
    state.update_settings(|s| s.app_lock = false).unwrap();
    set_pin(&state, "8642").unwrap();
    switch_app_lock(&state, true).unwrap();
    // A wrong PIN proves nothing, and tries that come too fast wait.
    for _ in 0..5 {
        assert_eq!(check_pin(&state, "1357").unwrap_err().to_string(), "That PIN is not right.");
    }
    assert!(check_pin(&state, "8642").unwrap_err().to_string().starts_with("Too many tries."));
}

#[test]
fn a_settings_file_turns_the_lock_on_where_there_is_a_pin_and_never_off() {
    assert_eq!([Some(true), Some(false), None].map(|wanted| lock_from_file(wanted, true)), [Some(true), None, None]);
    assert_eq!([Some(true), Some(false), None].map(|wanted| lock_from_file(wanted, false)), [None, None, None]);
}

#[test]
fn a_forgotten_pin_costs_the_sign_in_never_a_recording() {
    let dir = tempfile::tempdir().unwrap();
    let state = next_start(with_a_lock(dir.path()));
    assert!(state.lock.is_locked());
    // As at every sign-out (`unpair`): the token first, then its lock.
    state.token_store.sign_out(None).unwrap();
    *state.token.lock().unwrap() = None;
    state.forget_app_lock();
    assert!(!state.lock.is_locked() && !state.settings().app_lock);
    assert_eq!(state.app_lock(), Ok(None));
    let state = next_start(state);
    assert!(!state.lock.is_locked() && state.token.lock().unwrap().is_none());
    let code = include_str!("../commands.rs");
    // The settings ask the key store before they say "off", whoever changes them.
    let update = &code[code.find("pub fn update_settings(app: AppHandle, patch: SettingsPatch)").unwrap()..];
    let update = &update[..update.find("\n}\n").unwrap()];
    assert!(update.find("switch_app_lock(&state, on)?;").unwrap() < update.find("state.update_settings(|s| patch.apply(s))?").unwrap());
}

#[test]
fn another_person_who_signs_in_finds_nothing_of_the_last_one() {
    let code = include_str!("../commands.rs");
    let adopt = &code[code.find("async fn adopt_registration(").unwrap()..];
    let adopt = &adopt[..adopt.find("\n}\n").unwrap()];
    let at = |needle: &str| adopt.find(needle).unwrap_or_else(|| panic!("{needle}: {adopt}"));
    // The files go once the account has changed hands, under the queue lock, before the number of the sign-in moves on.
    let lock = at("let handed: Result<(), (AppError, bool)> = {");
    let gone = at("crate::owner::forget_person_before(&state.data_dir, outgoing.as_ref(), &incoming);");
    assert!(lock < at("crate::owner::hand_over(") && at("crate::owner::hand_over(") < gone && gone < at("state.end_sign_in(outgoing.clone());"), "{adopt}");
    // What is in memory goes once the new sign-in stands, before anything is shown.
    let asked = at("let same_person = crate::owner::same_person(state.owner().as_ref(), &incoming);");
    let memory = at("    if !same_person {\n        crate::dictation::cancel(app);\n");
    assert!(asked < lock && at("roll_back_keychain(&state, previous, settings_back, &signing_in);") < memory && memory < at("refresh_library_inner(app)"), "{adopt}");
    let list = memory + adopt[memory..].find("*library = LibraryCache::default();").expect("their list again");
    assert!(list < at("remove_file(paths::library(&state.data_dir))"), "a refresh that was on its way has written by then");
    assert!(at("remove_file(paths::library(&state.data_dir))") < at("crate::taskbar::recent_now(app);"), "Windows' own list of them too");
    // The same person who signs in again goes on dictating, into their own list.
    assert!(adopt.contains("    } else {\n        // Their own dictation goes on through it, and its text into their list.\n        state.dictation_sign_in.store("), "{adopt}");
}

#[test]
fn a_sign_in_cut_short_that_waits_shows_no_list_of_recordings() {
    use crate::owner::CutShort;
    let server = "https://ledger.example.test";
    let list = r#"{"since":"x","items":[{"id":"s1","updated_at":"2026-10-25T10:00:00Z"}]}"#;
    // The list on the disk may be the last person's: it goes when that sign-in is finished (`owner::finish_cut_short`), and
    // until then nobody sees it. Also where the start could not finish it, and where its token is only forgotten.
    for (named, blocked, waits) in [(true, false, CutShort::Nothing), (true, true, CutShort::Finish { pins: Vec::new() }), (false, false, CutShort::Forget)] {
        let dir = tempfile::tempdir().unwrap();
        crate::owner::Owner::new(server, Some("ayesha@example.test")).save(dir.path()).unwrap();
        crate::settings::Settings { server_url: named.then(|| server.into()), ..Default::default() }.save(&dir.path().join("settings.json")).unwrap();
        std::fs::write(paths::library(dir.path()), list).unwrap();
        let start = || crate::AppState::load(dir.path().to_path_buf(), None);
        assert_eq!(start().library.try_lock().unwrap().items.len(), 1);
        crate::owner::begin_sign_in(dir.path(), server, &[]).unwrap();
        if blocked {
            // What waits for the last person can't be set aside: its next copy is in the way.
            let mut usage = crate::net::uploader::UsageQueue::default();
            usage.push(crate::net::models::UsageReport { report_id: "u-a".into(), ..Default::default() });
            usage.save(&paths::usage(dir.path())).unwrap();
            std::fs::create_dir(paths::held(dir.path()).with_extension("json.tmp")).unwrap();
        }
        let state = start();
        assert_eq!((state.cut_short.lock().unwrap().clone(), state.library.try_lock().unwrap().items.len()), (waits, 0));
    }
}
