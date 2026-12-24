//! What the workspace's plan and the person's role allow (docs/API.md "Plans and features", "Workspaces, roles and
//! privacy", since v1.5), as the windows show it: the features they hide, the limits shown next to the usage, and
//! whether this computer may record. A server older than plans sends neither: every feature is on, there are no plan
//! limits, and the role is unknown (the app acts as a member).

use serde::Serialize;

use crate::net::models::ServerConfig;

/// The plan and role in `AppStatus.plan`.
#[derive(Clone, Debug, Default, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PlanInfo {
    /// The server sent a plan (a v1.5 server).
    pub known: bool,
    pub name: Option<String>,
    pub live_translate: bool,
    pub screen_moments: bool,
    pub ai_notes: bool,
    pub connector: bool,
    /// The plan's limits; none is no limit.
    pub monthly_minutes: Option<f64>,
    pub storage_bytes: Option<u64>,
    pub retention_days: Option<u32>,
    pub seats: Option<u32>,
    /// This month's minutes and the storage held, next to the limits.
    pub used_minutes: Option<f64>,
    pub used_storage_bytes: Option<u64>,
    pub workspace: Option<String>,
    /// `owner`, `admin`, `member` or `viewer`; none when the server did not say.
    pub role: Option<String>,
}

impl PlanInfo {
    /// From the last server config (none before the first one arrived). `screens_allowed` is false once the server
    /// answered `403 feature_not_in_plan` for screens, until a config says otherwise.
    pub fn from_config(config: Option<&ServerConfig>, screens_allowed: bool) -> Self {
        let Some(config) = config else {
            return Self { live_translate: true, screen_moments: screens_allowed, ai_notes: true, connector: true, ..Self::default() };
        };
        let plan = config.plan.as_ref();
        let limits = plan.and_then(|p| p.limits.clone()).unwrap_or_default();
        let used = plan.and_then(|p| p.used.clone()).unwrap_or_default();
        let usage = config.usage.as_ref();
        let role = config.workspace.as_ref().and_then(|w| w.role.as_deref()).map(|r| r.trim().to_ascii_lowercase()).filter(|r| ROLES.contains(&r.as_str()));
        Self {
            known: plan.is_some(),
            name: plan.and_then(|p| p.name.clone().or_else(|| p.key.clone())).filter(|n| !n.trim().is_empty()),
            live_translate: config.has_feature("live_translate"),
            screen_moments: config.has_feature("screen_moments") && screens_allowed,
            ai_notes: config.has_feature("ai_notes"),
            connector: config.has_feature("connector"),
            // Without a plan the server's own monthly cap (B20) is still the limit the usage runs against.
            monthly_minutes: if plan.is_some() { limits.monthly_minutes } else { usage.and_then(|u| u.limit_minutes).map(|m| m as f64) },
            storage_bytes: limits.storage_bytes,
            retention_days: limits.retention_days,
            seats: limits.seats,
            used_minutes: used.minutes.or(usage.map(|u| u.minutes)),
            used_storage_bytes: used.storage_bytes,
            workspace: config.workspace.as_ref().and_then(|w| w.name.clone()).filter(|n| !n.trim().is_empty()),
            role,
        }
    }

    /// A viewer opens what is shared with them and records nothing (`403 not_allowed` otherwise).
    pub fn can_record(&self) -> bool {
        self.role.as_deref() != Some("viewer")
    }
}

const ROLES: [&str; 4] = ["owner", "admin", "member", "viewer"];

/// What the app says for `403 feature_not_in_plan`, by the answer's `feature`.
pub fn feature_text(feature: Option<&str>) -> String {
    feature_text_with(feature, None)
}

/// The same with the answer's `lowest_plan` (since v1.6): which plan has it and where to ask for it, in the window's
/// language now.
pub fn feature_text_with(feature: Option<&str>, lowest_plan: Option<&str>) -> String {
    feature_text_with_in(&crate::words::now(), feature, lowest_plan)
}

/// Live captions in the plan that has them, as said when a caption token is refused for the plan. These four are said
/// through `words`, in the window's language.
pub const CAPTIONS_IN_PLAN: &str = "Live captions are in the :plan plan. Open Settings → Account → Plan & usage to ask for it.";
/// Dictation in the plan that has it.
pub const DICTATION_IN_PLAN: &str = "Dictation is in the :plan plan. Open Settings → Account → Plan & usage to ask for it.";
/// No plan on offer has live captions (or its name could not be read): the workspace owner decides.
pub const CAPTIONS_NOT_IN_PLAN: &str = "Live captions are not in your workspace's plan. The workspace owner can change the plan in the console.";
/// The same for dictation.
pub const DICTATION_NOT_IN_PLAN: &str = "Dictation is not in your workspace's plan. The workspace owner can change the plan in the console.";

/// [`feature_text_with`] in `words` (pure): live captions and dictation in its language, the others in English.
pub fn feature_text_with_in(words: &crate::words::Words, feature: Option<&str>, lowest_plan: Option<&str>) -> String {
    let plan = lowest_plan.map(str::trim).filter(|p| !p.is_empty() && p.len() <= 32);
    let said = match feature {
        Some("live_captions") => Some((CAPTIONS_IN_PLAN, CAPTIONS_NOT_IN_PLAN)),
        Some("dictation") => Some((DICTATION_IN_PLAN, DICTATION_NOT_IN_PLAN)),
        _ => None,
    };
    if let Some((in_plan, not_in_plan)) = said {
        return match plan {
            Some(plan) => crate::words::tr_with_in(words, in_plan, &[("plan", &plan_name(plan))]),
            None => crate::words::tr_in(words, not_in_plan),
        };
    }
    let what = match feature {
        Some("live_translate") => "Live Translate is",
        Some("screen_moments") => "Screen moments are",
        Some("ai_notes") => "Call notes, memory and Ask are",
        Some("connector") => "The Claude and ChatGPT connector is",
        Some("views") => "Roman Urdu and the other transcript views are",
        Some("double_check") => "Double-check is",
        Some("platform_transcription") => "Transcription on EchoLedger is",
        Some("team") => "A team workspace is",
        Some("premium_engines") => "The premium engines are",
        _ => "This is",
    };
    match plan {
        Some(plan) => format!("{what} in the {} plan. Open Settings → Account → Plan & usage to ask for it.", plan_name(plan)),
        None => format!("{what} not in your workspace's plan. The workspace owner can change the plan in the console."),
    }
}

/// Live Assist in the plan that has it, as said when a start is refused for the plan (`403 feature_not_in_plan`). These
/// four are written with the new name and said through `words::named`.
pub const ASSIST_IN_PLAN: &str = "Call Assistant is in the :plan plan. Open Settings → Account → Plan & usage to ask for it.";
/// A Live Assist mode (Deep, Max) in the plan that has it.
pub const ASSIST_MODE_IN_PLAN: &str = "This Call Assistant mode is in the :plan plan. Open Settings → Account → Plan & usage to ask for it.";
/// No plan on offer has it (or its name could not be read): the workspace owner decides.
pub const ASSIST_NOT_IN_PLAN: &str = "Call Assistant is not in your workspace's plan. The workspace owner can change the plan in the console.";
/// The same for a Live Assist mode.
pub const ASSIST_MODE_NOT_IN_PLAN: &str = "This Call Assistant mode is not in your workspace's plan. The workspace owner can change the plan in the console.";

/// What the app says when Live Assist is refused for the plan (pure), in `words`: `feature` as the answer names it
/// (`live_assist`, or `assist_mode` for a mode the plan leaves out) and the display name of the plan that has it, as
/// the plans on offer name it ("Pro"); with no name, the sentence that names no plan.
pub fn assist_refusal_in(words: &crate::words::Words, feature: Option<&str>, plan: Option<&str>) -> String {
    let mode = feature == Some("assist_mode");
    match plan.map(str::trim).filter(|p| !p.is_empty() && p.chars().count() <= 32) {
        Some(plan) => crate::words::tr_with_in(words, &crate::words::named(if mode { ASSIST_MODE_IN_PLAN } else { ASSIST_IN_PLAN }), &[("plan", plan)]),
        None => crate::words::tr_in(words, &crate::words::named(if mode { ASSIST_MODE_NOT_IN_PLAN } else { ASSIST_NOT_IN_PLAN })),
    }
}

/// [`assist_refusal_in`] in the window's language now.
pub fn assist_refusal(feature: Option<&str>, plan: Option<&str>) -> String {
    assist_refusal_in(&crate::words::now(), feature, plan)
}

/// The display name of the plan `key` among the plans on offer (pure): its name as the server writes it; none when it
/// is not on offer or has no name (the sentence then names no plan, never a key made into a name).
pub fn offered_name<'a>(plans: &'a [crate::net::models::OfferedPlan], key: Option<&str>) -> Option<&'a str> {
    let key = key?;
    plans.iter().find(|p| p.key == key).map(|p| p.name.trim()).filter(|n| !n.is_empty())
}

/// "pro" → "Pro", "business" → "Business" (a plan key as a name, when the answer gives only the key).
pub fn plan_name(key: &str) -> String {
    let mut chars = key.chars();
    chars.next().map(|c| c.to_uppercase().chain(chars.flat_map(|c| c.to_lowercase())).collect()).unwrap_or_default()
}

/// A plan's key as the server writes them (`pro`, `business`).
pub fn is_plan_key(plan: &str) -> bool {
    !plan.is_empty() && plan.len() <= 32 && plan.chars().all(|c| c.is_ascii_alphanumeric() || c == '_' || c == '-')
}

/// A promo code as typed, the way the server matches it: 6–24 of `A-Z 0-9 -`, without case or spaces around it.
pub fn promo_code_of(typed: &str) -> crate::error::AppResult<String> {
    let code = typed.trim().to_ascii_uppercase();
    if (6..=24).contains(&code.len()) && code.chars().all(|c| c.is_ascii_uppercase() || c.is_ascii_digit() || c == '-') {
        Ok(code)
    } else {
        Err(crate::error::AppError::msg("A promo code is 6 to 24 letters, digits or dashes. Check it and try again."))
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn config(extra: serde_json::Value) -> ServerConfig {
        let mut base = json!({
            "device": {"id": "d", "name": "Mac", "platform": "macos", "source_device": "desktop"},
            "server_time": "2026-11-06T09:00:00+00:00", "retention_days": 30,
            "upload": {"chunk_size_bytes": 5242880, "max_recording_bytes": 2147483648u64},
            "usage": {"month": "2026-11", "time_zone": "UTC", "period_start": "", "period_end": "", "minutes": 812.5, "cost_usd": 1.0,
                      "limit_minutes": 3000, "limit_usd": null, "warn_at_percent": 80, "warn": false, "limit_reached": false}
        });
        base.as_object_mut().unwrap().extend(extra.as_object().unwrap().clone());
        serde_json::from_value(base).unwrap()
    }

    #[test]
    fn a_plan_hides_what_it_leaves_out_and_gives_its_limits() {
        let c = config(json!({
            "plan": {"key": "personal", "name": "Personal", "features": {"live_translate": false, "screen_moments": true, "ai_notes": false, "connector": true},
                     "limits": {"monthly_minutes": 600, "storage_bytes": 5368709120u64, "retention_days": 90, "seats": null},
                     "used": {"minutes": 123, "storage_bytes": 456}},
            "workspace": {"id": 1, "name": "Acme team", "role": "owner"}
        }));
        let info = PlanInfo::from_config(Some(&c), true);
        assert!(info.known);
        assert_eq!(info.name.as_deref(), Some("Personal"));
        assert!(!info.live_translate && info.screen_moments && !info.ai_notes && info.connector);
        assert_eq!(info.monthly_minutes, Some(600.0));
        assert_eq!(info.storage_bytes, Some(5_368_709_120));
        assert_eq!(info.retention_days, Some(90));
        assert_eq!(info.seats, None);
        assert_eq!(info.used_minutes, Some(123.0));
        assert_eq!(info.used_storage_bytes, Some(456));
        assert_eq!(info.workspace.as_deref(), Some("Acme team"));
        assert_eq!(info.role.as_deref(), Some("owner"));
        assert!(info.can_record());
        // A 403 for screens turns them off until a config says otherwise.
        assert!(!PlanInfo::from_config(Some(&c), false).screen_moments);
    }

    #[test]
    fn an_older_server_has_every_feature_and_its_own_cap() {
        let info = PlanInfo::from_config(Some(&config(json!({}))), true);
        assert!(!info.known);
        assert!(info.live_translate && info.screen_moments && info.ai_notes && info.connector);
        assert_eq!(info.monthly_minutes, Some(3000.0), "the server's monthly cap");
        assert_eq!(info.used_minutes, Some(812.5));
        assert_eq!(info.role, None);
        assert!(info.can_record(), "an unknown role acts as a member");
        let none = PlanInfo::from_config(None, true);
        assert!(none.live_translate && none.screen_moments && !none.known);
    }

    #[test]
    fn a_viewer_records_nothing_and_odd_roles_count_as_unknown() {
        let viewer = PlanInfo::from_config(Some(&config(json!({"plan": {"features": {}}, "workspace": {"name": "Acme", "role": "Viewer"}}))), true);
        assert_eq!(viewer.role.as_deref(), Some("viewer"));
        assert!(!viewer.can_record());
        // A plan with unnamed features and no limits block: everything on, no limits, the usage's minutes.
        assert!(viewer.live_translate && viewer.screen_moments);
        assert_eq!(viewer.monthly_minutes, None);
        assert_eq!(viewer.used_minutes, Some(812.5));
        let odd = PlanInfo::from_config(Some(&config(json!({"plan": {"features": {}}, "workspace": {"role": "superuser"}}))), true);
        assert_eq!(odd.role, None);
        assert!(odd.can_record());
        // A malformed limits block is dropped on its own.
        let bad = PlanInfo::from_config(Some(&config(json!({"plan": {"features": {"live_translate": false}, "limits": "lots"}}))), true);
        assert!(!bad.live_translate);
        assert_eq!(bad.monthly_minutes, None);
    }

    #[test]
    fn feature_not_in_plan_reads_as_plain_words() {
        assert_eq!(feature_text(Some("live_translate")), "Live Translate is not in your workspace's plan. The workspace owner can change the plan in the console.");
        assert!(feature_text(Some("screen_moments")).starts_with("Screen moments are not in your workspace's plan."));
        assert!(feature_text(None).starts_with("This is not in your workspace's plan."));
        // Since v1.6 the answer names the lowest plan that has it.
        assert_eq!(feature_text_with(Some("views"), Some("pro")), "Roman Urdu and the other transcript views are in the Pro plan. Open Settings → Account → Plan & usage to ask for it.");
        assert!(feature_text_with(Some("live_translate"), Some("BUSINESS")).contains("in the Business plan"));
        assert!(feature_text_with(Some("views"), Some("  ")).contains("not in your workspace's plan"));
    }

    #[test]
    fn a_caption_or_dictation_refusal_is_said_in_the_window_s_language() {
        let english = crate::words::Words::default();
        assert_eq!(feature_text_with_in(&english, Some("live_captions"), Some("pro")), "Live captions are in the Pro plan. Open Settings → Account → Plan & usage to ask for it.");
        assert_eq!(feature_text_with_in(&english, Some("dictation"), Some("business")), "Dictation is in the Business plan. Open Settings → Account → Plan & usage to ask for it.");
        assert_eq!(feature_text_with_in(&english, Some("live_captions"), None), CAPTIONS_NOT_IN_PLAN);
        assert_eq!(feature_text_with_in(&english, Some("dictation"), Some(" ")), DICTATION_NOT_IN_PLAN);
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        let lines = [CAPTIONS_IN_PLAN, DICTATION_IN_PLAN, CAPTIONS_NOT_IN_PLAN, DICTATION_NOT_IN_PLAN];
        for line in lines {
            assert!(crate::words::known().iter().any(|k| k == line), "in src/i18n/coreWords.json: {line}");
            assert!(catalogue.get(line).is_some_and(|ur| ur.chars().any(|c| ('\u{0600}'..='\u{06FF}').contains(&c))), "Urdu for {line}");
        }
        let ur = crate::words::accept("ur", lines.iter().map(|l| (l.to_string(), catalogue[*l].clone())).collect());
        assert_eq!(ur.lines.len(), 4, "every line taken");
        let said = feature_text_with_in(&ur, Some("live_captions"), Some("pro"));
        assert_eq!(said, catalogue[CAPTIONS_IN_PLAN].replace(":plan", "\u{2068}Pro\u{2069}"), "the plan's name kept as it is, isolated");
        assert!(!said.replace("Pro", "").chars().any(|c| c.is_ascii_alphabetic()), "no other Latin word: {said}");
        let said = feature_text_with_in(&ur, Some("dictation"), Some("pro"));
        assert_eq!(said, catalogue[DICTATION_IN_PLAN].replace(":plan", "\u{2068}Pro\u{2069}"));
        assert_eq!(feature_text_with_in(&ur, Some("live_captions"), None), catalogue[CAPTIONS_NOT_IN_PLAN]);
        assert_eq!(feature_text_with_in(&ur, Some("dictation"), None), catalogue[DICTATION_NOT_IN_PLAN]);
        // The other features stay as they were.
        assert_eq!(feature_text_with_in(&ur, Some("live_translate"), None), feature_text(Some("live_translate")));
    }

    fn plans() -> Vec<crate::net::models::OfferedPlan> {
        let plan = |key: &str, name: &str| crate::net::models::OfferedPlan { key: key.into(), name: name.into(), ..Default::default() };
        vec![plan("free", "Free"), plan("pro", "Pro"), plan("business", "Business"), plan("unnamed", "  ")]
    }

    #[test]
    fn a_live_assist_refusal_names_the_plan_as_people_read_it() {
        let english = crate::words::Words::default();
        let plans = plans();
        // A plan with no live modes (Practice only): the cheapest plan with Live Assist, by its display name.
        let pro = offered_name(&plans, Some("pro"));
        assert_eq!(assist_refusal_in(&english, Some("live_assist"), pro), crate::words::old_name_now("Live Assist is in the Pro plan. Open Settings → Account → Plan & usage to ask for it."));
        // Deep or Max on Pro: the plan's display name as the server writes it ("Business"), never the key ("business").
        let business = offered_name(&plans, Some("business"));
        assert_eq!(business, Some("Business"));
        assert_eq!(assist_refusal_in(&english, Some("assist_mode"), business), crate::words::old_name_now("This Live Assist mode is in the Business plan. Open Settings → Account → Plan & usage to ask for it."));
        // Not on offer, or no name: the sentence that names no plan.
        assert_eq!(offered_name(&plans, Some("team")), None);
        assert_eq!(offered_name(&plans, Some("unnamed")), None);
        assert_eq!(offered_name(&plans, None), None);
        assert_eq!(assist_refusal_in(&english, Some("live_assist"), None), crate::words::old_name_now("Live Assist is not in your workspace's plan. The workspace owner can change the plan in the console."));
        assert_eq!(assist_refusal_in(&english, Some("assist_mode"), None), crate::words::old_name_now("This Live Assist mode is not in your workspace's plan. The workspace owner can change the plan in the console."));
    }

    #[test]
    fn a_live_assist_refusal_is_said_in_urdu_in_an_urdu_window() {
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        // Each in both names (ca_names on and off).
        let lines: Vec<String> = [ASSIST_IN_PLAN, ASSIST_MODE_IN_PLAN, ASSIST_NOT_IN_PLAN, ASSIST_MODE_NOT_IN_PLAN].into_iter().flat_map(|l| [l.to_string(), crate::assist::stop::named(l, false)]).collect();
        for line in &lines {
            assert!(crate::words::known().contains(line), "in src/i18n/coreWords.json: {line}");
            assert!(catalogue.get(line).is_some_and(|ur| ur.chars().any(|c| ('\u{0600}'..='\u{06FF}').contains(&c))), "Urdu for {line}");
        }
        let ur = crate::words::accept("ur", lines.iter().map(|l| (l.clone(), catalogue[l].clone())).collect());
        let said = assist_refusal_in(&ur, Some("live_assist"), Some("Pro"));
        // The name the core says now (the new one with every Call Assistant flag on: ECHOLEDGER_TEST_CA_FLAGS_ON=1).
        let old = |line: &str| catalogue[&crate::words::named(line)].clone();
        assert_eq!(said, old(ASSIST_IN_PLAN).replace(":plan", "\u{2068}Pro\u{2069}"), "the plan's name kept as it is, isolated");
        assert!(!said.replace("Pro", "").chars().any(|c| c.is_ascii_alphabetic()), "no other Latin word: {said}");
        let generic = assist_refusal_in(&ur, Some("assist_mode"), None);
        assert_eq!(generic, old(ASSIST_MODE_NOT_IN_PLAN));
        assert_eq!(crate::words::tr_in(&ur, ASSIST_MODE_NOT_IN_PLAN), old(ASSIST_MODE_NOT_IN_PLAN).replace("لائیو اسسٹ", "کال اسسٹنٹ"), "with ca_names");
    }
}
