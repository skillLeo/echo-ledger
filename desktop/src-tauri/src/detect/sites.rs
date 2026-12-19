//! Site rules: which web app a browser tree shows, judged from its window titles (Windows) or active-tab URLs
//! (macOS with Automation granted). Pure and data-driven; the user can add rules in Settings (`siteRules`).

use serde::{Deserialize, Serialize};

use super::classify::SourceApp;

/// `app` of a rule that blocks recording instead of naming a call app.
pub const NEVER: &str = "never";

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct SiteRule {
    /// Built-ins: `builtin.<name>`; user rules: UUID v4.
    pub id: String,
    /// `source_app` wire value, or `never` (never-record rule).
    pub app: String,
    /// Matched against tab URLs (macOS) and as a substring of titles.
    pub host: Option<String>,
    /// Case-insensitive starts-with (after trimming).
    pub title_prefix: Option<String>,
    /// Case-insensitive contains.
    pub title_contains: Option<String>,
    /// Case-insensitive equality after removing the browser suffix.
    pub title_equals: Option<String>,
    /// Higher wins; never-record rules use 100.
    pub priority: u8,
    pub enabled: bool,
    /// What Settings calls a rule "Always ignore" made: the app's name ("WhatsApp") or the calling site's product
    /// ("Slack"). None for the rules typed in Settings and the built-ins; an older version reads past it.
    #[serde(default)]
    pub label: Option<String>,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum SiteVerdict {
    App { app: String, rule_id: String },
    Never { rule_id: String },
    Unknown,
}

fn builtin(id: &str, app: &str, host: &str, prefix: Option<&str>, contains: Option<&str>, equals: Option<&str>, priority: u8) -> SiteRule {
    SiteRule {
        id: format!("builtin.{id}"),
        app: app.into(),
        host: Some(host.into()),
        title_prefix: prefix.map(Into::into),
        title_contains: contains.map(Into::into),
        title_equals: equals.map(Into::into),
        priority,
        enabled: true,
        label: None,
    }
}

/// The rules shipped with the app, in table order (the order breaks priority ties).
pub fn builtin_rules() -> Vec<SiteRule> {
    vec![
        builtin("meet", "google_meet", "meet.google.com", Some("Meet - "), Some("Google Meet"), None, 30),
        builtin("zoom", "zoom", "zoom.us", None, Some("Zoom Meeting"), Some("Zoom"), 30),
        builtin("teams", "microsoft_teams", "teams.microsoft.com", None, Some("Microsoft Teams"), None, 30),
        builtin("teams_live", "microsoft_teams", "teams.live.com", None, None, None, 30),
        builtin("whatsapp_web", "whatsapp_web", "web.whatsapp.com", None, Some("WhatsApp"), None, 10),
        builtin("never_chatgpt", NEVER, "chatgpt.com", None, Some("ChatGPT"), None, 100),
        builtin("never_claude", NEVER, "claude.ai", None, None, None, 100),
        builtin("never_gemini", NEVER, "gemini.google.com", None, None, None, 100),
    ]
}

/// The assessment group (V23-13): test and exam pages, where the "Record?" prompt offers recording only and screen help
/// is refused. The same list as web/resources/data/call-sites.json's group "assessment" (a test compares them); this
/// copy holds where the file can't be read. A path names only those pages of a site.
pub const ASSESSMENT: [&str; 14] = [
    "hackerrank.com",
    "codility.com",
    "coderpad.io",
    "codesignal.com",
    "testgorilla.com",
    "hirevue.com",
    "leetcode.com/assessment",
    "hackerearth.com",
    "mettl.com",
    "karat.com",
    "imocha.io",
    "examity.com",
    "proctoru.com",
    "honorlock.com",
];

/// Whether an address or a host is a test or exam page: the known sites' assessment group, else the built-in copy.
pub fn is_assessment(url_or_host: &str) -> bool {
    let sites = super::web_calls::now();
    if sites.sites.iter().any(|s| s.kind == super::web_calls::SiteKind::Assessment) {
        return sites.is_assessment(url_or_host);
    }
    let fallback = super::web_calls::CallSites {
        version: 0,
        sites: vec![super::web_calls::KnownSite {
            id: "assessment".into(),
            kind: super::web_calls::SiteKind::Assessment,
            name: None,
            domains: ASSESSMENT.iter().map(|d| d.to_string()).collect(),
            titles: Vec::new(),
            source_app: None,
        }],
    };
    fallback.is_assessment(url_or_host)
}

/// Window-title suffixes browsers append (Edge puts a zero-width space inside "Microsoft Edge").
const BROWSER_SUFFIXES: [&str; 8] = [
    " - Google Chrome",
    " - Microsoft\u{200b} Edge",
    " - Microsoft Edge",
    " \u{2014} Mozilla Firefox",
    " - Mozilla Firefox",
    " - Brave",
    " - Opera",
    " - Vivaldi",
];

/// The page title without the browser's name at the end.
pub fn strip_browser_suffix(title: &str) -> &str {
    let trimmed = title.trim_end();
    BROWSER_SUFFIXES.iter().find_map(|s| trimmed.strip_suffix(s)).unwrap_or(trimmed)
}

/// A host in its ASCII form, lower case (pure): an internationalised name in punycode, so its Unicode and its
/// punycode spelling are one site (`bücher.example` and `xn--bcher-kva.example`).
pub fn ascii_host(host: &str) -> String {
    let host = host.trim().trim_end_matches('.').to_ascii_lowercase();
    if host.is_ascii() {
        return host;
    }
    tauri::Url::parse(&format!("http://{host}/")).ok().and_then(|u| u.host_str().map(str::to_string)).unwrap_or(host)
}

/// Host of a URL (`https://user@Meet.Google.com:443/abc` → `meet.google.com`); `None` when there is none.
pub fn url_host(url: &str) -> Option<String> {
    let rest = url.trim();
    let rest = rest.split_once("://").map_or(rest, |(_, r)| r);
    let authority = rest.split(['/', '?', '#']).next().unwrap_or("");
    let authority = authority.rsplit_once('@').map_or(authority, |(_, h)| h);
    let host = if authority.starts_with('[') {
        authority.split_once(']').map_or(authority, |(h, _)| h).trim_start_matches('[')
    } else {
        authority.split(':').next().unwrap_or("")
    };
    let host = ascii_host(host);
    (!host.is_empty()).then_some(host)
}

/// The tab URLs in `osascript` output (`get URL of active tab of every window` prints `url1, url2`; windows
/// without a tab print `missing value`).
pub fn parse_osascript_list(output: &str) -> Vec<String> {
    output.split(", ").map(str::trim).filter(|u| !u.is_empty() && *u != "missing value").map(str::to_string).collect()
}

fn pattern(value: &Option<String>) -> Option<String> {
    value.as_deref().map(str::trim).filter(|v| !v.is_empty()).map(str::to_lowercase)
}

/// Does `rule` match one window title? Any non-empty title field, or the host appearing in the title.
pub fn rule_matches_title(rule: &SiteRule, title: &str) -> bool {
    let page = strip_browser_suffix(title).trim().to_lowercase();
    if page.is_empty() {
        return false;
    }
    pattern(&rule.title_prefix).is_some_and(|p| page.starts_with(&p))
        || pattern(&rule.title_contains).is_some_and(|p| page.contains(&p))
        || pattern(&rule.title_equals).is_some_and(|p| page == p)
        || pattern(&rule.host).is_some_and(|h| page.contains(&h))
}

/// Does `rule` match one tab URL? Its host equals the rule's host or is a subdomain of it.
pub fn rule_matches_url(rule: &SiteRule, url: &str) -> bool {
    let (Some(host), Some(want)) = (url_host(url), pattern(&rule.host)) else { return false };
    let want = ascii_host(&want);
    host == want || host.strip_suffix(want.as_str()).is_some_and(|rest| rest.ends_with('.'))
}

/// User rules followed by the built-ins they do not replace (a user rule with a built-in's id replaces it). The
/// order is the tie-break order.
pub fn effective_rules(user: &[SiteRule]) -> Vec<SiteRule> {
    let mut rules: Vec<SiteRule> = user.to_vec();
    rules.extend(builtin_rules().into_iter().filter(|b| !user.iter().any(|u| u.id == b.id)));
    rules
}

fn usable(rule: &SiteRule) -> bool {
    rule.enabled && (rule.app == NEVER || SourceApp::from_wire(&rule.app).is_some_and(|a| a.desktop_knows()))
}

fn rule_matches(rule: &SiteRule, titles: &[String], urls: &[String]) -> bool {
    titles.iter().any(|t| rule_matches_title(rule, t)) || urls.iter().any(|u| rule_matches_url(rule, u))
}

/// Does a never-record rule kept by host match a calling site the titles name (Windows reads titles only, so
/// "Always ignore Slack", kept as slack.com, holds there too)?
fn never_matches_titles(rule: &SiteRule, titles: &[String]) -> bool {
    // Only the rules the prompt's second look kept carry a name ([`SiteRule::label`]): with it off, titles match as before.
    if rule.label.is_none() {
        return false;
    }
    let Some(want) = pattern(&rule.host) else { return false };
    let want = ascii_host(&want);
    let sites = super::web_calls::now();
    sites.domains_in_titles(titles).any(|domain| super::web_calls::under(domain, &want))
}

/// Judges every title and URL of one browser tree: any never-record match wins, then the call rule with the
/// highest priority (ties: user rules first, then table order), else unknown.
pub fn match_site(titles: &[String], urls: &[String], user: &[SiteRule]) -> SiteVerdict {
    let rules: Vec<SiteRule> = effective_rules(user).into_iter().filter(usable).collect();
    if let Some(never) = rules.iter().find(|r| r.app == NEVER && (rule_matches(r, titles, urls) || never_matches_titles(r, titles))) {
        return SiteVerdict::Never { rule_id: never.id.clone() };
    }
    let mut best: Option<&SiteRule> = None;
    for rule in rules.iter().filter(|r| r.app != NEVER && rule_matches(r, titles, urls)) {
        if best.is_none_or(|b| rule.priority > b.priority) {
            best = Some(rule);
        }
    }
    best.map_or(SiteVerdict::Unknown, |r| SiteVerdict::App { app: r.app.clone(), rule_id: r.id.clone() })
}

/// What the explainer shows for a matched rule: its host, else its id.
pub fn site_of(rule_id: &str, user: &[SiteRule]) -> String {
    effective_rules(user).into_iter().find(|r| r.id == rule_id).and_then(|r| r.host.filter(|h| !h.trim().is_empty())).unwrap_or_else(|| rule_id.to_string())
}

/// Is `name` (a non-browser image name or bundle id) blocked by an enabled user never-record rule?
pub fn never_by_name(name: &str, user: &[SiteRule]) -> bool {
    let name = name.trim();
    !name.is_empty()
        && effective_rules(user)
            .iter()
            .filter(|r| r.enabled && r.app == NEVER)
            .any(|r| r.title_equals.as_deref().is_some_and(|e| e.trim().eq_ignore_ascii_case(name)))
}

/// The call app a user rule names a non-browser app by (its image name or bundle id): "Always record" on the prompt.
pub fn app_by_name(name: &str, user: &[SiteRule]) -> Option<SourceApp> {
    let name = name.trim();
    if name.is_empty() {
        return None;
    }
    user.iter()
        .filter(|r| r.enabled && r.app != NEVER && usable(r))
        .find(|r| r.title_equals.as_deref().is_some_and(|e| e.trim().eq_ignore_ascii_case(name)))
        .and_then(|r| SourceApp::from_wire(&r.app))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn never_host(host: &str) -> SiteRule {
        SiteRule { id: "5d7c1b2a-0000-4000-8000-000000000001".into(), app: NEVER.into(), host: Some(host.into()), title_prefix: None, title_contains: None, title_equals: None, priority: 100, enabled: true, label: None }
    }

    fn titles(list: &[&str]) -> Vec<String> {
        list.iter().map(|t| t.to_string()).collect()
    }

    #[test]
    fn a_site_ignored_by_host_holds_where_only_titles_are_read() {
        // "Always ignore Slack", kept as slack.com: on Windows the tab's title says Slack.
        let slack = SiteRule { label: Some("Slack".into()), ..never_host("slack.com") };
        let rule_id = slack.id.clone();
        let user = [slack];
        assert_eq!(match_site(&titles(&["Daily standup - Acme - Slack - Google Chrome"]), &[], &user), SiteVerdict::Never { rule_id: rule_id.clone() });
        // A title that only mentions it, or another site, is not it.
        assert_eq!(match_site(&titles(&["Slack migration plan - Google Docs"]), &[], &user), SiteVerdict::Unknown);
        assert_eq!(match_site(&titles(&["Discord | #general"]), &[], &user), SiteVerdict::Unknown);
        // By address, as before.
        assert_eq!(match_site(&[], &["https://app.slack.com/huddle/T1/C2".into()], &user), SiteVerdict::Never { rule_id });
        // A rule for one host under a product's domain is that host only.
        let only_app = [SiteRule { label: Some("Slack".into()), ..never_host("app.slack.com") }];
        assert_eq!(match_site(&titles(&["Daily - Slack"]), &[], &only_app), SiteVerdict::Unknown);
        // A switched-off rule matches nothing.
        let off = [SiteRule { enabled: false, label: Some("Slack".into()), ..never_host("slack.com") }];
        // A rule without a name (typed in Settings, kept with the prompt's second look off) matches titles as before.
        assert_eq!(match_site(&titles(&["Daily standup - Acme - Slack"]), &[], &[never_host("slack.com")]), SiteVerdict::Unknown);
        assert_eq!(match_site(&titles(&["Daily - Slack"]), &[], &off), SiteVerdict::Unknown);
    }

    #[test]
    fn a_unicode_site_and_its_punycode_are_one_site() {
        assert_eq!(ascii_host("Bücher.Example."), "xn--bcher-kva.example");
        assert_eq!(url_host("https://bücher.example/a").as_deref(), Some("xn--bcher-kva.example"));
        let rule = never_host("bücher.example");
        assert!(rule_matches_url(&rule, "https://xn--bcher-kva.example/x"));
        assert!(rule_matches_url(&never_host("xn--bcher-kva.example"), "https://shop.bücher.example/"));
        assert_eq!(crate::detect::web_calls::site_host("Bücher.example"), "xn--bcher-kva.example");
    }

    #[test]
    fn titles_never_add_matches_to_call_rules() {
        // The built-in Zoom rule still names Zoom only as it did ("Zoom Meeting", "Zoom"), never "Pricing - Zoom".
        assert_eq!(match_site(&titles(&["Plans & Pricing - Zoom"]), &[], &[]), SiteVerdict::Unknown);
        assert_eq!(match_site(&titles(&["Zoom Meeting"]), &[], &[]), SiteVerdict::App { app: "zoom".into(), rule_id: "builtin.zoom".into() });
    }

    #[test]
    fn a_rule_s_label_is_kept_and_older_files_read() {
        let labelled = SiteRule { label: Some("Slack".into()), ..never_host("slack.com") };
        let json = serde_json::to_value(&labelled).unwrap();
        assert_eq!(json["label"], "Slack");
        assert!(serde_json::to_value(never_host("slack.com")).unwrap()["label"].is_null());
        // A rule written before labels reads with none.
        let old = serde_json::json!({"id": "x", "app": "never", "host": "claude.ai", "titlePrefix": null, "titleContains": null, "titleEquals": null, "priority": 100, "enabled": true});
        assert_eq!(serde_json::from_value::<SiteRule>(old).unwrap().label, None);
    }
}
