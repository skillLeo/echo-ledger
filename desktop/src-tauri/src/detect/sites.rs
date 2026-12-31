//! Site rules: which web app a browser tree shows, judged from its window titles (Windows) or active-tab URLs
//! (macOS with Automation granted). Pure and data-driven; the user can add rules in Settings (`siteRules`).

use serde::{Deserialize, Serialize};

use super::classify::SourceApp;

/// `app` of a rule that blocks recording instead of naming a call app.
pub const NEVER: &str = "never";

/// What is kept of a page without a host in front of a window, never more of its address (`prompt::front_pages`): a file
/// of this computer.
pub const FILE: &str = "file://";
/// An extension's page.
pub const EXTENSION: &str = "extension://";
/// Any other page without a host.
pub const PAGE: &str = "page://";
/// A page whose address isn't known: where titles are read, its window's title speaks for it.
pub const UNREAD: &str = "unread://";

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
    /// A never-record site in front of one window and another page in front of another: which of them uses the microphone
    /// can't be told, so nothing starts by itself and the person is asked. `page` is the call page the question names, as
    /// `urls` keeps it; none for any other page, and where only a title speaks of a call.
    Beside { page: Option<String> },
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

/// Whether an address or a host is a test or exam page: the known sites' assessment group (the list in use always has
/// one: `web_calls::current` adds the built-in one to a list without).
pub fn is_assessment(url_or_host: &str) -> bool {
    super::web_calls::now().is_assessment(url_or_host)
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

/// The host a kept page is named by: none for one without a host ([`FILE`], [`UNREAD`] and the like).
pub fn named_host(page: &str) -> Option<&str> {
    match page.split_once("://") {
        Some(("file" | "extension" | "page" | "unread", _)) => None,
        _ => Some(page),
    }
}

/// A window title's page: without the browser's name, a private window's marker and direction marks (pure).
fn page_title(title: &str) -> String {
    let plain: String = title.chars().filter(|c| !matches!(c, '\u{200E}' | '\u{200F}' | '\u{202A}'..='\u{202E}' | '\u{2066}'..='\u{2069}')).collect();
    strip_browser_suffix(&super::names::without_private_marker(&plain)).trim().to_string()
}

/// What browsers call a new tab, lower case: English, Arabic (Chrome and Edge, then Firefox) and Urdu.
const NEW_TAB: [&str; 4] = ["new tab", "علامة تبويب جديدة", "لسان جديد", "نیا ٹیب"];

/// Whether a window title is a page's: a new tab is none ("New Tab", Edge's "New tab - Personal"), nor is a window with
/// nothing but the browser's own name (Firefox's new tab) or an empty page's address.
fn titles_a_page(title: &str) -> bool {
    let page = page_title(title).to_lowercase();
    let name = page.trim_end_matches(" private browsing");
    let browser = BROWSER_SUFFIXES.iter().any(|s| s.trim_start_matches(|c: char| !c.is_alphanumeric()).eq_ignore_ascii_case(name));
    let new_tab = NEW_TAB.iter().any(|words| page.strip_prefix(*words).is_some_and(|rest| !rest.starts_with(char::is_alphanumeric)));
    !page.is_empty() && page != "about:blank" && !browser && !new_tab
}

/// Whether a window title is a never-record site's: as its rule says, or by the site's own name ("New chat - Claude" for
/// claude.ai) where no call rule knows the title (a meeting may be called "Gemini"). The person's own call site goes by its
/// name although a call rule knows it, where an address isn't known (`unread`).
fn never_titled(rule: &SiteRule, title: &str, rules: &[SiteRule], sites: &super::web_calls::CallSites, unread: bool) -> bool {
    if rule_matches_title(rule, title) {
        return true;
    }
    let Some(want) = pattern(&rule.host).map(|h| ascii_host(&h)) else { return false };
    let named = sites.by_title(&page_title(title)).filter(|s| s.domains.iter().any(|d| super::web_calls::under(d, &want)));
    named.is_some_and(|s| (unread && s.kind == super::web_calls::SiteKind::Call) || !rules.iter().any(|r| r.app != NEVER && rule_matches_title(r, title)))
}

/// Whether a page's address isn't known, so titles count: none was read, or one is [`UNREAD`].
fn unknown_address(urls: &[String]) -> bool {
    urls.is_empty() || urls.iter().any(|u| u == UNREAD)
}

fn usable_rules(user: &[SiteRule]) -> Vec<SiteRule> {
    effective_rules(user).into_iter().filter(usable).collect()
}

/// The titles and the addresses among these that are a never-record site's (pure), a title without a private window's
/// marker.
pub fn never_pages(titles: &[String], urls: &[String], user: &[SiteRule]) -> (Vec<String>, Vec<String>) {
    let (rules, sites, unread) = (usable_rules(user), super::web_calls::now(), unknown_address(urls));
    let never = || rules.iter().filter(|r| r.app == NEVER);
    let titled = titles.iter().filter(|t| never().any(|r| never_titled(r, t, &rules, &sites, unread)));
    let addressed = urls.iter().filter(|u| never().any(|r| rule_matches_url(r, u)));
    (titled.map(|t| super::names::without_private_marker(t)).collect(), addressed.cloned().collect())
}

/// The call rule with the highest priority that matches (ties: user rules first, then table order).
fn call_rule<'a>(rules: &'a [SiteRule], titles: &[String], urls: &[String]) -> Option<&'a SiteRule> {
    let mut best: Option<&SiteRule> = None;
    for rule in rules.iter().filter(|r| r.app != NEVER && rule_matches(r, titles, urls)) {
        if best.is_none_or(|b| rule.priority > b.priority) {
            best = Some(rule);
        }
    }
    best
}

/// Judges one browser tree by the pages in front of its windows ([`match_site_but`] with every call app on).
pub fn match_site(titles: &[String], urls: &[String], user: &[SiteRule]) -> SiteVerdict {
    match_site_but(titles, urls, user, &|_| false)
}

/// Judges one browser tree by the pages in front of its windows (pure). Without a never-record site among them: the best
/// call rule, else unknown. Such a site alone is never recorded. Beside one nothing starts by itself, as which page uses the
/// microphone can't be told: every other page is asked about, a call page by name ([`SiteVerdict::Beside`]). A call app that
/// isn't recorded by itself (`off`) is never asked about: alone beside the site it stays that app, and so unrecorded. What
/// another page is, a title says only where an address isn't known ([`UNREAD`], or none read).
pub fn match_site_but(titles: &[String], urls: &[String], user: &[SiteRule], off: &dyn Fn(&str) -> bool) -> SiteVerdict {
    let (rules, sites, unread) = (usable_rules(user), super::web_calls::now(), unknown_address(urls));
    let app = |r: &SiteRule| SiteVerdict::App { app: r.app.clone(), rule_id: r.id.clone() };
    let never = || rules.iter().filter(|r| r.app == NEVER);
    let titled = |r: &SiteRule, t: &str| never_titled(r, t, &rules, &sites, unread);
    let call = call_rule(&rules, titles, urls);
    // By the site's own name alone a title only keeps a call from starting by itself (a caller may be called Claude).
    let first = never().find(|r| rule_matches(r, titles, urls) || never_matches_titles(r, titles) || (call.is_some() && titles.iter().any(|t| titled(r, t))));
    let Some(first) = first else { return call.map_or(SiteVerdict::Unknown, app) };
    // A never-record rule by a page's title says nothing of which address is its page's.
    let worded = never().any(|r| pattern(&r.host).is_none() && titles.iter().any(|t| rule_matches_title(r, t)));
    let (never_urls, other_urls): (Vec<&String>, Vec<&String>) =
        urls.iter().filter(|&u| u != UNREAD || titles.is_empty()).partition(|&u| never().any(|r| rule_matches_url(r, u)));
    let other_titles: Vec<&String> = titles.iter().filter(|&t| titles_a_page(t) && !never().any(|r| titled(r, t))).collect();
    let (mut named, mut silent): (Option<&String>, Option<&SiteRule>) = (None, None);
    let mut other = false;
    for &url in &other_urls {
        let rule = call_rule(&rules, &[], std::slice::from_ref(url));
        let known = url_host(url).and_then(|h| sites.by_host(&h).map(|(s, _)| s)).filter(|s| s.kind == super::web_calls::SiteKind::Call);
        let is_off = rule.map(|r| r.app.as_str()).or(known.and_then(|s| s.source_app.as_deref())).is_some_and(off);
        match rule {
            Some(r) if is_off => silent = silent.or(Some(r)),
            _ if !is_off && (rule.is_some() || known.is_some()) => named = named.or(Some(url)),
            _ => other = true,
        }
    }
    if unread {
        for &title in &other_titles {
            match call_rule(&rules, std::slice::from_ref(title), &[]).filter(|r| off(&r.app)) {
                Some(r) => silent = silent.or(Some(r)),
                None => other = true,
            }
        }
    }
    let others = !other_titles.is_empty();
    let call_page = named.is_some() || silent.is_some();
    let beside = if other_urls.is_empty() { unread && others } else { others || (!worded && (call_page || !never_urls.is_empty())) };
    if !beside {
        return SiteVerdict::Never { rule_id: first.id.clone() };
    }
    match (named, silent) {
        (Some(page), _) => SiteVerdict::Beside { page: Some(page.clone()) },
        (None, Some(r)) if !other => app(r),
        _ => SiteVerdict::Beside { page: None },
    }
}

/// The call app of a page beside a never-record site, whatever else is open (pure): by its address, by a title only where an
/// address isn't known, as [`match_site_but`] reads them; of several such pages the one [`call_rule`] takes.
pub fn call_page_beside(titles: &[String], urls: &[String], user: &[SiteRule]) -> Option<SourceApp> {
    if !matches!(match_site(titles, urls, user), SiteVerdict::Beside { .. }) {
        return None;
    }
    let (rules, sites, unread) = (usable_rules(user), super::web_calls::now(), unknown_address(urls));
    let never = || rules.iter().filter(|r| r.app == NEVER);
    let another = |title: &str| titles_a_page(title) && !never().any(|r| never_titled(r, title, &rules, &sites, unread));
    let titles: Vec<String> = titles.iter().filter(|&t| unread && another(t)).cloned().collect();
    let urls: Vec<String> = urls.iter().filter(|&u| !never().any(|r| rule_matches_url(r, u))).cloned().collect();
    call_rule(&rules, &titles, &urls).and_then(|r| SourceApp::from_wire(&r.app))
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

    /// What is decided in a word: "app google_meet" (starts by itself), "ask web.whatsapp.com", "ask" (no name), "never" or
    /// "unknown". `off` is a call app that isn't recorded by itself.
    fn judged(t: &[&str], u: &[&str], user: &[SiteRule], off: &str) -> String {
        match match_site_but(&titles(t), &titles(u), user, &|app| app == off) {
            SiteVerdict::App { app, .. } => format!("app {app}"),
            SiteVerdict::Beside { page: Some(page) } => format!("ask {page}"),
            SiteVerdict::Beside { page: None } => "ask".into(),
            SiteVerdict::Never { .. } => "never".into(),
            SiteVerdict::Unknown => "unknown".into(),
        }
    }

    #[test]
    fn beside_an_ai_site_nothing_starts_by_itself_and_every_other_page_is_asked_about() {
        for ai in ["claude.ai", "chatgpt.com", "gemini.google.com"] {
            for (page, wanted) in [
                ("meet.google.com", "ask meet.google.com"),
                ("app.zoom.us", "ask app.zoom.us"),
                ("us02web.zoom.us", "ask us02web.zoom.us"),
                ("teams.microsoft.com", "ask teams.microsoft.com"),
                ("web.whatsapp.com", "ask web.whatsapp.com"),
                ("app.slack.com", "ask app.slack.com"),
                ("calls.example.test", "ask"),
                (FILE, "ask"),
                (EXTENSION, "ask"),
                (PAGE, "ask"),
                (UNREAD, "ask"),
                ("chatgpt.com", "never"),
            ] {
                assert_eq!(judged(&[], &[ai, page], &[], ""), wanted, "{ai}, {page}");
                assert_eq!(judged(&[], &[page, ai], &[], ""), wanted, "{page}, {ai}");
            }
            assert_eq!(judged(&[], &[ai], &[], ""), "never", "{ai}");
        }
        // More than two: a call page before any other page.
        assert_eq!(judged(&[], &["web.whatsapp.com", "claude.ai", "meet.google.com", FILE], &[], ""), "ask web.whatsapp.com");
        assert_eq!(judged(&[], &[FILE, "claude.ai", "web.whatsapp.com"], &[], ""), "ask web.whatsapp.com");
        // Without such a site nothing changed: a call page is its app, a page nobody knows is unknown.
        assert_eq!(judged(&[], &["web.whatsapp.com", FILE], &[], ""), "app whatsapp_web");
        assert_eq!(judged(&[], &["calls.example.test", "meet.google.com"], &[], ""), "app google_meet");
        assert_eq!(judged(&[], &[FILE], &[], ""), "unknown");
        assert_eq!(judged(&["WhatsApp tips - YouTube - Google Chrome"], &[], &[], ""), "app whatsapp_web");
    }

    #[test]
    fn a_title_counts_only_where_an_address_is_not_known_and_starts_nothing() {
        let cases: [(&[&str], &[&str], &str); 18] = [
            // No address known.
            (&["ChatGPT - Google Chrome", "Meet - abc-defg-hij - Google Chrome"], &[], "ask"),
            (&["ChatGPT - Google Chrome", "Meet - abc-defg-hij - Google Chrome (Incognito)"], &[], "ask"),
            (&["New chat - Claude - Google Chrome", "Meet - abc-defg-hij - Google Chrome"], &[], "ask"),
            (&["ChatGPT - Google Chrome", "Meet - Weekly planning - Google Chrome"], &[], "ask"),
            (&["ChatGPT - Google Chrome", "Zoom Meeting - Google Chrome"], &[], "ask"),
            (&["ChatGPT - Google Chrome", "WhatsApp tips - YouTube - Google Chrome"], &[], "ask"),
            (&["New chat - Claude - Google Chrome", "WhatsApp - Google Chrome"], &[], "ask"),
            // One not known: its window may be any of them.
            (&["New chat - Claude - Google Chrome", "Zoom Meeting - Google Chrome"], &["claude.ai", UNREAD], "ask"),
            // Every address known: the titles say nothing more.
            (&["New chat - Claude - Google Chrome", "Zoom Meeting - Google Chrome"], &["claude.ai"], "never"),
            (&["ChatGPT - Google Chrome", "WhatsApp message help - Google Chrome"], &["chatgpt.com"], "never"),
            (&["ChatGPT - Google Chrome", "WhatsApp tips - YouTube - Google Chrome"], &["chatgpt.com", "youtube.com"], "ask"),
            (&["Trip to Lisbon - Google Chrome", "Zoom Meeting - Google Chrome"], &["chatgpt.com", "chatgpt.com"], "never"),
            // A new tab, a browser's own name and an empty page are no page.
            (&["ChatGPT - Google Chrome", "New Tab - Google Chrome"], &[], "never"),
            (&["ChatGPT - Google Chrome", "علامة تبويب جديدة - Google Chrome"], &[], "never"),
            (&["ChatGPT - Google Chrome", "نیا ٹیب - Google Chrome"], &[], "never"),
            (&["ChatGPT \u{2014} Mozilla Firefox", "لسان جديد \u{2014} Mozilla Firefox"], &[], "never"),
            (&["ChatGPT \u{2014} Mozilla Firefox", "Mozilla Firefox"], &[], "never"),
            (&["ChatGPT - Google Chrome", "about:blank - Google Chrome"], &[], "never"),
        ];
        for (t, u, wanted) in cases {
            assert_eq!(judged(t, u, &[], ""), wanted, "{t:?} {u:?}");
        }
    }

    #[test]
    fn a_never_record_site_opened_after_the_addresses_were_read_is_told_by_its_title() {
        let slack = [never_host("slack.com")];
        let notes = [SiteRule { title_contains: Some("Private notes".into()), host: None, ..never_host("") }];
        let cases: [(&str, &[SiteRule]); 5] = [("ChatGPT", &[]), ("New chat - Claude", &[]), ("Google Gemini", &[]), ("Daily - Acme - Slack", &slack), ("Private notes", &notes)];
        for (title, user) in cases {
            let beside = [format!("{title} - Google Chrome"), "Meet - abc-defg-hij - Google Chrome".to_string()];
            assert_eq!(judged(&[&beside[0], &beside[1]], &["meet.google.com"], user, ""), "ask meet.google.com", "{title}");
        }
        // In the same window, in front of the call.
        for title in ["ChatGPT - Google Chrome", "New chat - Claude - Google Chrome"] {
            assert_eq!(judged(&[title], &["meet.google.com"], &[], ""), "ask meet.google.com", "{title}");
        }
    }

    #[test]
    fn beside_the_person_s_own_never_record_site_nothing_starts_by_itself() {
        // Typed in Settings, for a site that is built in too and for any other.
        for host in ["claude.ai", "calls.example.test"] {
            let user = [never_host(host)];
            assert_eq!(judged(&[], &[host, "meet.google.com"], &user, ""), "ask meet.google.com", "{host}");
            assert_eq!(judged(&[], &[host, "chatgpt.com", FILE], &user, ""), "ask", "{host}");
            assert_eq!(judged(&[], &[host, "chatgpt.com"], &user, ""), "never", "{host}");
            assert_eq!(judged(&[], &[host], &user, ""), "never", "{host}");
        }
    }

    #[test]
    fn a_call_site_of_the_person_s_own_never_goes_by_its_title_where_no_address_is_known() {
        for (host, title) in [("teams.microsoft.com", "Calendar | Microsoft Teams - Google Chrome"), ("zoom.us", "Zoom Meeting - Google Chrome")] {
            // Typed in Settings, and kept by the prompt.
            for label in [None, Some("Theirs".to_string())] {
                let user = [SiteRule { label, ..never_host(host) }];
                assert_eq!(judged(&[title], &[], &user, ""), "never", "{host}");
                assert_eq!(judged(&[title, "Meet - abc-defg-hij - Google Chrome"], &[], &user, ""), "ask", "{host}");
            }
        }
        // Where the address is known it decides: this one isn't the site they named.
        assert_eq!(judged(&["Standup | Microsoft Teams - Google Chrome"], &["teams.live.com"], &[never_host("teams.microsoft.com")], ""), "app microsoft_teams");
    }

    #[test]
    fn a_call_app_that_is_switched_off_is_not_named_beside_an_ai_site() {
        assert_eq!(judged(&[], &["claude.ai", "web.whatsapp.com"], &[], "whatsapp_web"), "app whatsapp_web", "it stays that app, and so unrecorded");
        assert_eq!(judged(&[], &["claude.ai", "meet.google.com"], &[], "google_meet"), "app google_meet");
        assert_eq!(judged(&["ChatGPT - Google Chrome", "Meet - abc-defg-hij - Google Chrome"], &[], &[], "google_meet"), "app google_meet", "by its title");
        assert_eq!(judged(&[], &["claude.ai", "web.whatsapp.com", FILE], &[], "whatsapp_web"), "ask");
        assert_eq!(judged(&[], &["claude.ai", "web.whatsapp.com", "meet.google.com"], &[], "whatsapp_web"), "ask meet.google.com");
    }

    #[test]
    fn the_call_page_beside_a_never_record_site_is_told_whatever_else_is_open() {
        type Pages = &'static [&'static str];
        const MEET: &str = "Meet - abc-defg-hij - Google Chrome";
        const CLAUDE: &str = "New chat - Claude - Google Chrome";
        const REPORT: &str = "Report - Google Docs - Google Chrome";
        let (meet, whatsapp) = (Some(SourceApp::GoogleMeet), Some(SourceApp::WhatsappWeb));
        let cases: [(Pages, Pages, Option<SourceApp>); 18] = [
            // By its address, with an ordinary page there or without.
            (&[], &["meet.google.com", "claude.ai"], meet),
            (&[], &["docs.google.com", "meet.google.com", "claude.ai"], meet),
            (&[], &[FILE, "claude.ai", "web.whatsapp.com"], whatsapp),
            // By its title where no address is known, or one isn't; not where each is.
            (&[MEET, CLAUDE], &[], meet),
            (&[MEET, REPORT, CLAUDE], &[], meet),
            (&[REPORT, MEET, CLAUDE], &["claude.ai", UNREAD], meet),
            (&[MEET, CLAUDE], &["claude.ai"], None),
            // Of several the one a browser without such a site goes by.
            (&[], &["web.whatsapp.com", "meet.google.com", "claude.ai"], meet),
            (&["WhatsApp - Google Chrome", MEET, CLAUDE], &[], meet),
            // No call page: an ordinary one, none, one nobody knows, and a call site that has no name here.
            (&[], &["claude.ai", "docs.google.com"], None),
            (&[CLAUDE, REPORT], &[], None),
            (&[], &["claude.ai"], None),
            (&[CLAUDE], &[], None),
            (&[], &["claude.ai", "calls.example.test"], None),
            (&[], &["claude.ai", "app.slack.com"], None),
            // No never-record site: a call page is a meeting then.
            (&[], &["meet.google.com", "docs.google.com"], None),
            (&[MEET, REPORT], &[], None),
            (&[], &[], None),
        ];
        for (t, u, wanted) in cases {
            assert_eq!(call_page_beside(&titles(t), &titles(u), &[]), wanted, "{t:?} {u:?}");
        }
        // A site of the person's own, also when it is a call site: that one is never the call.
        const TEAMS: &str = "Calendar | Microsoft Teams - Google Chrome";
        let own: [(&str, Pages, Pages, Option<SourceApp>); 5] = [
            ("calls.example.test", &[], &["calls.example.test", "meet.google.com", "docs.google.com"], meet),
            ("meet.google.com", &[], &["meet.google.com", "docs.google.com"], None),
            ("meet.google.com", &[], &["meet.google.com", "docs.google.com", "web.whatsapp.com"], whatsapp),
            ("teams.microsoft.com", &[TEAMS, REPORT], &[], None),
            ("teams.microsoft.com", &[TEAMS, REPORT, MEET], &[], meet),
        ];
        for (host, t, u, wanted) in own {
            assert_eq!(call_page_beside(&titles(t), &titles(u), &[never_host(host)]), wanted, "{host}: {t:?} {u:?}");
        }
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
