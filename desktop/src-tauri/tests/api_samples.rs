//! The answers the real server gives (docs/api-samples, kept true by the server's ApiSamplesTest) read with this app's own
//! models. Fakes in the other tests repeat what their author believes; these files are what the server sends.

use std::path::PathBuf;

use desktop_lib::net::models::{
    AccountDto, AccountExport, CompleteResponse, CreateSessionResponse, Entitlements, LibraryResponse, ListDeleted, ListResponse, ListsResponse,
    RecordingUpload, RegisterResponse, Retention, RetentionPreview, ServerConfig, SttTokenResponse,
};
use desktop_lib::translate::protocol::LiveTranslateToken;
use serde::de::DeserializeOwned;

fn sample(name: &str) -> String {
    let path = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("../../docs/api-samples").join(format!("{name}.json"));
    std::fs::read_to_string(&path).unwrap_or_else(|e| panic!("{}: {e}", path.display()))
}

fn reads<T: DeserializeOwned>(name: &str, failures: &mut Vec<String>) {
    if let Err(e) = serde_json::from_str::<T>(&sample(name)) {
        failures.push(format!("{name}: {e}"));
    }
}

#[test]
fn the_desktop_reads_every_real_answer_it_has_a_model_for() {
    let mut failures = Vec::new();
    reads::<RegisterResponse>("auth_password", &mut failures);
    reads::<ServerConfig>("config", &mut failures);
    reads::<AccountDto>("account", &mut failures);
    reads::<AccountExport>("account_export", &mut failures);
    reads::<SttTokenResponse>("stt_token", &mut failures);
    reads::<SttTokenResponse>("stt_token_soniox_first", &mut failures);
    reads::<LiveTranslateToken>("live_translate_token", &mut failures);
    reads::<CreateSessionResponse>("session_open", &mut failures);
    reads::<CreateSessionResponse>("session_finish", &mut failures);
    reads::<CreateSessionResponse>("session_create", &mut failures);
    reads::<RecordingUpload>("recording_status", &mut failures);
    reads::<CompleteResponse>("recording_complete", &mut failures);
    reads::<LibraryResponse>("library", &mut failures);
    reads::<LibraryResponse>("library_folder", &mut failures);
    reads::<Entitlements>("entitlements", &mut failures);
    // Since 2.0.0-m: lists.
    reads::<ListsResponse>("lists", &mut failures);
    reads::<ListsResponse>("list_order", &mut failures);
    reads::<ListResponse>("list_create", &mut failures);
    reads::<ListResponse>("list_update", &mut failures);
    reads::<ListDeleted>("list_delete", &mut failures);
    // Since 2.0.0-am: keeping recordings.
    reads::<Retention>("settings_retention", &mut failures);
    reads::<Retention>("settings_retention_locked", &mut failures);
    reads::<Retention>("settings_retention_update", &mut failures);
    reads::<RetentionPreview>("settings_retention_preview", &mut failures);
    assert!(failures.is_empty(), "{}", failures.join("\n"));
}

#[test]
fn the_account_carries_its_picture_password_and_pending_email_since_2_0_0_l() {
    let account: AccountDto = serde_json::from_str(&sample("account")).unwrap();
    assert_eq!(account.has_password, Some(true));
    assert_eq!((account.avatar_url.as_deref(), account.avatar_version, account.pending_email.as_deref()), (None, None, None));
    assert_eq!(account.passkeys_available, Some(true));
    let avatar: serde_json::Value = serde_json::from_str(&sample("account_avatar")).unwrap();
    assert!(avatar["avatar_version"].as_u64().is_some() && avatar["avatar_url"].as_str().is_some());
    let options: desktop_lib::net::models::AuthOptions = serde_json::from_str(&sample("auth_options")).unwrap();
    assert_eq!(options.password_rules.map(|r| r.min), Some(12));
    let two_step: serde_json::Value = serde_json::from_str(&sample("account_two_factor")).unwrap();
    assert!(desktop_lib::my_account::qr_rows(two_step["otpauth_uri"].as_str().unwrap()).is_some());
}

#[test]
fn the_account_carries_its_colour_and_language_since_2_0_0_r() {
    // BE-06: the avatar's colour, picked once by the server, and the interface language, the same on every device.
    let account: AccountDto = serde_json::from_str(&sample("account")).unwrap();
    assert_eq!(account.avatar_color, Some(1));
    assert_eq!(account.language.as_deref(), Some("en"));
    // Handed to the window as the server wrote them; an older server's account has neither.
    let shown = serde_json::to_value(&account).unwrap();
    assert_eq!((shown["avatar_color"].as_u64(), shown["language"].as_str()), (Some(1), Some("en")));
    let older: AccountDto = serde_json::from_str(r#"{"name":"A","email":"a@example.test","avatar_color":"teal","language":7}"#).unwrap();
    assert_eq!((older.avatar_color, older.language.as_deref()), (None, None));
    let shown = serde_json::to_value(&older).unwrap();
    assert!(shown.get("avatar_color").is_none() && shown.get("language").is_none());
}

#[test]
fn the_account_carries_how_long_recordings_are_kept_since_2_0_0_al() {
    // STO-A: the person's choice (null: never chose), what goes, the days in use, the plan's, each choice and Trash.
    let account: AccountDto = serde_json::from_str(r#"{"name":"A","email":"a@example.test","retention":{"days":null,"scope":"audio","effective_days":30,
        "default_days":30,"max_days":365,"never_allowed":false,"options":[{"days":7,"available":true,"lowest_plan":null},{"days":0,"available":false,"lowest_plan":"ultra"}],
        "custom":{"min":1,"max":365},"trash_days":7,"trash_hours":168}}"#).unwrap();
    let kept = account.retention.clone().expect("read");
    assert_eq!((kept.days, kept.scope.as_str(), kept.effective_days, kept.default_days, kept.max_days, kept.never_allowed), (None, "audio", Some(30), Some(30), Some(365), false));
    assert_eq!(kept.options.iter().map(|o| (o.days, o.available, o.lowest_plan.as_deref())).collect::<Vec<_>>(), [(7, true, None), (0, false, Some("ultra"))]);
    assert_eq!((kept.custom.map(|c| (c.min, c.max)), kept.trash_days, kept.trash_hours), (Some((1, 365)), Some(7), Some(168)));
    // Handed to the window with its nulls kept: null means something there (never chose, never deleted, no limit).
    let shown = serde_json::to_value(&account).unwrap();
    assert!(shown["retention"].get("days").is_some_and(serde_json::Value::is_null));
    assert_eq!(shown["retention"]["options"][1]["lowest_plan"], "ultra");
    // Never delete, chosen: nothing applies; a scope this app doesn't know reads as audio only.
    let never: AccountDto = serde_json::from_str(r#"{"retention":{"days":0,"scope":"everything","effective_days":null,"default_days":null,"max_days":null,"never_allowed":true,"options":[]}}"#).unwrap();
    let never = never.retention.expect("read");
    assert_eq!((never.days, never.scope.as_str(), never.effective_days, never.never_allowed), (Some(0), "audio", None, true));
    // An older server, or an answer that isn't the object: no rows.
    for older in [r#"{"name":"A"}"#, r#"{"retention":null}"#, r#"{"retention":"30"}"#] {
        let account: AccountDto = serde_json::from_str(older).unwrap();
        assert!(account.retention.is_none(), "{older}");
        assert!(serde_json::to_value(&account).unwrap().get("retention").is_none(), "{older}");
    }
    // The preview of a shorter choice.
    let preview: desktop_lib::net::models::RetentionPreview = serde_json::from_str(r#"{"days":7,"scope":"all","recordings":42,"bytes":3328599654,"trash_days":7}"#).unwrap();
    assert_eq!((preview.days, preview.scope.as_str(), preview.recordings, preview.bytes, preview.trash_days), (7, "all", 42, 3_328_599_654, Some(7)));
}

#[test]
fn the_locks_on_keeping_recordings_are_the_servers_since_2_0_0_am() {
    // The window shows these as they come: 60 and 90 days in Pro, Never delete in Business, 7, 14 and 30 open.
    let locked: Retention = serde_json::from_str(&sample("settings_retention_locked")).unwrap();
    assert_eq!(
        locked.options.iter().map(|o| (o.days, o.available, o.lowest_plan.as_deref())).collect::<Vec<_>>(),
        [(7, true, None), (14, true, None), (30, true, None), (60, false, Some("pro")), (90, false, Some("pro")), (0, false, Some("business"))]
    );
    let shown = serde_json::to_value(&locked).unwrap();
    assert_eq!(shown["options"][5]["lowest_plan"], "business");
    assert!(shown["options"][0].get("lowest_plan").is_some_and(serde_json::Value::is_null));
}

#[test]
fn the_account_names_staff_and_lists_the_workspaces_as_the_server_sends_them() {
    // v1.6 (P4): the switcher's list and the avatar menu's Admin panel come from this answer.
    let account: desktop_lib::net::models::AccountDto = serde_json::from_str(&sample("account")).expect("account.json");
    assert!(account.super_admin);
    assert_eq!(account.workspaces.len(), 1);
    assert_eq!(account.workspaces[0].name, "Personal");
    assert_eq!(account.workspaces[0].role.as_deref(), Some("owner"));
    assert_eq!(account.workspaces[0].current, Some(true));
}

#[test]
fn the_config_says_no_update_announcement_or_maintenance_when_there_is_none() {
    // v1.6 (P2.7): the real answer carries the three fields as null; they read as nothing to show.
    let config: desktop_lib::net::models::ServerConfig = serde_json::from_str(&sample("config")).expect("config.json");
    assert_eq!((config.app_update, config.announcement, config.maintenance), (None, None, None));
}

#[test]
fn windows_10_follows_the_call_app_unless_the_server_turns_it_off() {
    // The server sends the switch on for everyone unless an admin turns it off, which it sends as false; a server from
    // before the switch sends nothing, which reads as on too.
    use desktop_lib::audio::sound_route::FLAG;
    use desktop_lib::ui_flags::on_unless_off;
    let config: ServerConfig = serde_json::from_str(&sample("config")).expect("config.json");
    let flags = config.ui_flags.as_ref();
    assert_eq!(flags.and_then(|f| f.get(FLAG)), Some(&serde_json::Value::Bool(true)), "the real answer carries it");
    assert!(on_unless_off(flags, FLAG));
    assert!(on_unless_off(Some(&serde_json::json!({ "ui_v2.shell": true })), FLAG), "no row of its own: everyone");
    assert!(on_unless_off(None, FLAG), "no flags at all");
    assert!(!on_unless_off(Some(&serde_json::json!({ "aud_win10_follow": false })), FLAG), "the admin's off");
}

#[test]
fn every_feature_reaches_the_page_in_the_registry_order_the_server_sends() {
    let raw = sample("entitlements");
    let sent: serde_json::Map<String, serde_json::Value> = serde_json::from_str::<serde_json::Value>(&raw).unwrap()["features"]
        .as_object()
        .cloned()
        .unwrap();
    // serde_json's own map sorts its keys, so the order is read from the text itself.
    let mut in_text: Vec<&str> = sent.keys().map(String::as_str).collect();
    in_text.sort_by_key(|k| raw.find(&format!("\"{k}\": {{")).unwrap_or(usize::MAX));
    let entitlements: Entitlements = serde_json::from_str(&raw).unwrap();
    assert_eq!(entitlements.features.len(), 14);
    assert_eq!(entitlements.features.keys().collect::<Vec<_>>(), in_text);
    assert_eq!(entitlements.features.keys().next(), Some("record"));
    let wire = serde_json::to_string(&entitlements).unwrap();
    let mut on_wire = in_text.clone();
    on_wire.sort_by_key(|k| wire.find(&format!("\"{k}\":{{")).unwrap_or(usize::MAX));
    assert_eq!(on_wire, in_text, "the page gets them in the same order");
}

#[test]
fn an_answer_with_soniox_first_says_who_stands_behind_it_and_how_its_numbers_are_shown_since_2_0_0_dc() {
    let first: SttTokenResponse = serde_json::from_str(&sample("stt_token_soniox_first")).unwrap();
    assert_eq!((first.provider.as_deref(), first.falls_back, first.keeps_sound), (Some("soniox"), true, true));
    assert_eq!(first.grants.len(), 2);
    assert!(first.grants.iter().all(|grant| grant.joins_numbers()));
    let today: SttTokenResponse = serde_json::from_str(&sample("stt_token")).unwrap();
    assert!(!today.falls_back && !today.keeps_sound && !today.grants.iter().any(|grant| grant.joins_numbers()));
}
