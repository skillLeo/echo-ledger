//! Which site a browser's tab using the microphone shows, as the "Record?" prompt names it. Web calling sites go by
//! their product's name ("Google Meet"); AI chat and voice sites and any other site by their host ("claude.ai"), never
//! more of the address. The known sites come from the server (`GET /api/config/call-sites`, kept with its ETag, asked
//! again once a day) and fall back to the same file the server serves, web/resources/data/call-sites.json, built into
//! the app (one copy, never a second hand-made list); the newer of the two is used.
//! The hosts come from the tabs' addresses (a Mac with Automation allowed; Windows' address bar); where only a tab's
//! title is read, a known site is told by its name standing whole at the title's start or end ("Standup - Slack").

use std::path::{Path, PathBuf};
use std::sync::{Arc, RwLock};
use std::time::Duration;

use serde::{Deserialize, Serialize};

use super::sites::strip_browser_suffix;

/// The known sites as of this build.
pub const FALLBACK: &str = include_str!("../../../../web/resources/data/call-sites.json");

/// What a known site is.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum SiteKind {
    /// Meetings, huddles, web phones: named by the product.
    Call,
    /// An AI chat or voice site: named by its host, its prompt offers "Never for" first.
    Ai,
    /// A test or exam page (V23-13's assessment group): the prompt offers recording only, never the Assistant, and screen
    /// help is refused there. A domain may name a path ("leetcode.com/assessment").
    Assessment,
    /// A kind a later list adds: its sites are left out.
    #[serde(other)]
    Unknown,
}

/// One known site.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize)]
pub struct KnownSite {
    pub id: String,
    pub kind: SiteKind,
    /// The product's name, as its makers write it; none names it by its host.
    #[serde(default)]
    pub name: Option<String>,
    /// Its domains (a host is the domain or under it); its rules keep the first one a tab matched.
    pub domains: Vec<String>,
    /// How its tab's title names it: a whole part of the title, at its start or its end, any case.
    #[serde(default)]
    pub titles: Vec<String>,
    /// The `source_app` it is (its mark, and what "Always record" records it as), when the app knows one.
    #[serde(default)]
    pub source_app: Option<String>,
}

#[derive(Clone, Debug, Deserialize)]
struct FileDto {
    version: u32,
    sites: Vec<KnownSite>,
}

/// The known sites, with the version of their list.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CallSites {
    pub version: u32,
    pub sites: Vec<KnownSite>,
}

impl CallSites {
    /// A list as the server sends it; the sites that don't read (no domain, a domain with capitals or no dot) are left out.
    pub fn parse(body: &str) -> Result<Self, String> {
        let file: FileDto = serde_json::from_str(body).map_err(|e| e.to_string())?;
        let readable = |s: &KnownSite, d: &String| {
            let (host, path) = d.split_once('/').map_or((d.as_str(), None), |(h, p)| (h, Some(p)));
            host.contains('.') && *d == d.to_ascii_lowercase() && path.is_none_or(|p| s.kind == SiteKind::Assessment && !p.is_empty() && !p.contains(['?', '#']))
        };
        let sites = file
            .sites
            .into_iter()
            .filter(|s| s.kind != SiteKind::Unknown && !s.domains.is_empty() && s.domains.iter().all(|d| readable(s, d)))
            .collect();
        Ok(Self { version: file.version, sites })
    }

    /// The list built into the app.
    pub fn fallback() -> Self {
        Self::parse(FALLBACK).expect("web/resources/data/call-sites.json reads")
    }

    /// The known site a host belongs to, with the domain it matched. A domain with a path is matched only by the same
    /// entry, as [`Self::assessment_entry`] keeps it from a tab's address.
    pub fn by_host(&self, host: &str) -> Option<(&KnownSite, &str)> {
        let host = site_host(host);
        self.sites.iter().find_map(|s| s.domains.iter().find(|d| if d.contains('/') { host == **d } else { under(&host, d) }).map(|d| (s, d.as_str())))
    }

    /// The assessment entry with a path a tab's address is on (`https://leetcode.com/assessment/42` →
    /// `leetcode.com/assessment`): the list's own words, never the rest of the address.
    pub fn assessment_entry(&self, url: &str) -> Option<String> {
        let host = super::sites::url_host(url)?;
        let rest = url.trim().split_once("://").map_or(url.trim(), |(_, r)| r);
        let path = rest.split_once('/').map_or("", |(_, p)| p).split(['?', '#']).next().unwrap_or("").to_ascii_lowercase();
        self.sites.iter().filter(|s| s.kind == SiteKind::Assessment).flat_map(|s| s.domains.iter()).find_map(|d| {
            let (want, want_path) = d.split_once('/')?;
            let on = under(&site_host(&host), want) && (path == want_path || path.strip_prefix(want_path).is_some_and(|r| r.starts_with('/')));
            on.then(|| d.clone())
        })
    }

    /// The test and exam pages' domains, in the list's order (a domain may carry a path: `leetcode.com/assessment`).
    pub fn assessment_domains(&self) -> impl Iterator<Item = &str> + '_ {
        self.sites.iter().filter(|s| s.kind == SiteKind::Assessment).flat_map(|s| s.domains.iter().map(String::as_str))
    }

    /// Whether an address or a host is a test or exam page (the assessment group).
    pub fn is_assessment(&self, url_or_host: &str) -> bool {
        if self.assessment_entry(url_or_host).is_some() {
            return true;
        }
        let host = super::sites::url_host(url_or_host).unwrap_or_default();
        let entry = url_or_host.trim().to_ascii_lowercase();
        self.sites
            .iter()
            .filter(|s| s.kind == SiteKind::Assessment)
            .flat_map(|s| s.domains.iter())
            .any(|d| if d.contains('/') { entry == *d } else { under(&site_host(&host), d) })
    }

    /// The known site a window title names: its name, whole, as the title's first or last part.
    pub fn by_title(&self, title: &str) -> Option<&KnownSite> {
        let (first, last) = end_parts(title);
        if first.is_empty() && last.is_empty() {
            return None;
        }
        self.sites.iter().find(|s| s.titles.iter().any(|t| {
            let t = t.to_lowercase();
            t == first || t == last
        }))
    }

    /// The calling sites' domains the titles name (a never-record rule kept by host holds where only titles are read).
    pub fn domains_in_titles<'a>(&'a self, titles: &'a [String]) -> impl Iterator<Item = &'a str> + 'a {
        titles.iter().filter_map(|t| self.by_title(t)).flat_map(|s| s.domains.iter().map(String::as_str))
    }
}

static CURRENT: RwLock<Option<Arc<CallSites>>> = RwLock::new(None);

/// The known sites in use now: the newer of the server's last answer and the built-in list.
pub fn now() -> Arc<CallSites> {
    if let Some(sites) = CURRENT.read().unwrap_or_else(|p| p.into_inner()).as_ref() {
        return sites.clone();
    }
    let sites = Arc::new(CallSites::fallback());
    *CURRENT.write().unwrap_or_else(|p| p.into_inner()) = Some(sites.clone());
    sites
}

/// Uses `sites` from now on.
pub fn install(sites: CallSites) {
    *CURRENT.write().unwrap_or_else(|p| p.into_inner()) = Some(Arc::new(sites));
}

/// The server's answer, kept with its ETag.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct Kept {
    pub etag: Option<String>,
    pub body: String,
}

pub fn kept_path(data_dir: &Path) -> PathBuf {
    data_dir.join("call-sites.json")
}

fn load_kept(data_dir: &Path) -> Option<Kept> {
    std::fs::read(kept_path(data_dir)).ok().and_then(|b| serde_json::from_slice(&b).ok())
}

/// The list to use (pure but for the file read): the server's last answer or the built-in one, whichever is newer, with
/// the built-in test and exam pages added when it has none of its own ([`with_assessment`]).
pub fn current(data_dir: &Path) -> CallSites {
    let built_in = CallSites::fallback();
    let list = match load_kept(data_dir).and_then(|k| CallSites::parse(&k.body).ok()).filter(|s| !s.sites.is_empty()) {
        Some(kept) if kept.version >= built_in.version => kept,
        _ => built_in.clone(),
    };
    with_assessment(list, &built_in)
}

/// A list with the test and exam pages always in it (pure): its own when it has any, else the built-in ones, so the
/// Assistant stays off there whatever list a server sends.
pub fn with_assessment(mut list: CallSites, built_in: &CallSites) -> CallSites {
    if !list.sites.iter().any(|s| s.kind == SiteKind::Assessment) {
        list.sites.extend(built_in.sites.iter().filter(|s| s.kind == SiteKind::Assessment).cloned());
    }
    list
}

/// Asks the server for a newer list (with the kept ETag) and keeps a new answer; a server without the list answers none.
pub async fn refresh(api: &crate::net::api::ApiClient, data_dir: &Path) -> Result<bool, crate::error::AppError> {
    let kept = load_kept(data_dir);
    let Some((body, etag)) = api.call_sites(kept.as_ref().and_then(|k| k.etag.as_deref())).await? else { return Ok(false) };
    if CallSites::parse(&body).map(|s| s.sites.is_empty()).unwrap_or(true) {
        return Ok(false);
    }
    let _ = crate::privacy::diag::write_atomic(&kept_path(data_dir), &serde_json::to_vec(&Kept { etag, body }).unwrap_or_default());
    Ok(true)
}

/// The list is read at start and asked for again once a day (an hour after an ask that failed).
pub fn spawn_refresh(app: tauri::AppHandle) {
    use tauri::Manager;
    tauri::async_runtime::spawn(async move {
        loop {
            let state = app.state::<crate::AppState>();
            install(current(&state.data_dir));
            let asked = match state.api() {
                Ok(api) => refresh(&api, &state.data_dir).await.map_err(|_| ()),
                Err(_) => Err(()),
            };
            if asked == Ok(true) {
                install(current(&state.data_dir));
            }
            let wait = if asked.is_ok() { Duration::from_secs(24 * 60 * 60) } else { Duration::from_secs(60 * 60) };
            tokio::time::sleep(wait).await;
        }
    });
}

/// Whether `host` is `domain` or a host under it (`us02web.zoom.us` is under `zoom.us`).
pub fn under(host: &str, domain: &str) -> bool {
    host == domain || host.strip_suffix(domain).is_some_and(|rest| rest.ends_with('.'))
}

/// A host as a site is named: lower case and in its ASCII form, without a trailing dot or a leading `www.`.
pub fn site_host(host: &str) -> String {
    let host = super::sites::ascii_host(host);
    host.strip_prefix("www.").filter(|rest| rest.contains('.')).map(str::to_string).unwrap_or(host)
}

/// What sets a title's parts apart ("Standup - Acme - Slack", "Discord | #general").
const PARTS: [&str; 5] = [" - ", " | ", " · ", " \u{2014} ", " \u{2013} "];

/// The first and the last part of a page's title (one part when it has no separator).
fn end_parts(title: &str) -> (String, String) {
    let page = strip_browser_suffix(title).trim();
    let first = PARTS.iter().filter_map(|p| page.find(p)).min().map_or(page, |at| &page[..at]);
    let last = PARTS.iter().filter_map(|p| page.rfind(p).map(|at| at + p.len())).max().map_or(page, |at| &page[at..]);
    (first.trim().to_lowercase(), last.trim().to_lowercase())
}

/// The site a browser's tab shows, as the prompt names it and its rules keep it.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct TabSite {
    /// The host its rules keep: a known site's domain, or the tab's own host without `www.`.
    pub host: String,
    /// A calling site's product name ("Google Meet"); None names it by its host.
    pub product: Option<String>,
    /// The `source_app` it is, when the app knows one (its mark; what "Always record" records it as).
    pub source_app: Option<String>,
    /// An AI chat or voice site: "Never for" comes first.
    pub ai: bool,
    /// A test or exam page: recording only, never the Assistant.
    pub assessment: bool,
}

impl TabSite {
    fn known(site: &KnownSite, domain: &str) -> Self {
        // A path entry is kept by its host ("leetcode.com/assessment" → leetcode.com).
        let host = domain.split('/').next().unwrap_or(domain).to_string();
        let product = site.name.clone().filter(|n| !n.trim().is_empty());
        Self { host, product, source_app: site.source_app.clone(), ai: site.kind == SiteKind::Ai, assessment: site.kind == SiteKind::Assessment }
    }
}

/// The site of a browser's tab using the microphone (pure), from its tabs' hosts (`hosts`: one per window, the tab in
/// front) or its windows' titles: a test or exam page first (the Assistant must stay off there), then a calling site,
/// as the tab in a call is the one using the microphone; then a known AI site; else the one site its tabs show. None when nothing can be read, or when its windows show several
/// other sites (which of them uses the microphone can't be told).
pub fn tab_site(sites: &CallSites, hosts: &[String], titles: &[String]) -> Option<TabSite> {
    // A page without a host has no name (`sites::named_host`).
    let hosts: Vec<&str> = hosts.iter().filter_map(|h| super::sites::named_host(h)).collect();
    let known: Vec<(&KnownSite, &str)> = hosts.iter().filter_map(|h| sites.by_host(h)).collect();
    let titled: Vec<&KnownSite> = titles.iter().filter_map(|t| sites.by_title(t)).collect();
    // A test or exam page open in any of its windows first: recording only, never the Assistant.
    for kind in [SiteKind::Assessment, SiteKind::Call, SiteKind::Ai] {
        if let Some((site, domain)) = known.iter().find(|(s, _)| s.kind == kind) {
            return Some(TabSite::known(site, domain));
        }
        if let Some(site) = titled.iter().find(|s| s.kind == kind) {
            return Some(TabSite::known(site, &site.domains[0]));
        }
    }
    let mut seen: Vec<String> = hosts.iter().map(|h| site_host(h)).filter(|h| !h.is_empty()).collect();
    seen.sort();
    seen.dedup();
    match seen.as_slice() {
        [one] => Some(TabSite { host: one.clone(), product: None, source_app: None, ai: false, assessment: false }),
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn hosts(list: &[&str]) -> Vec<String> {
        list.iter().map(|h| h.to_string()).collect()
    }

    fn site(h: &[&str], t: &[&str]) -> Option<TabSite> {
        tab_site(&CallSites::fallback(), &hosts(h), &hosts(t))
    }

    fn product(h: &[&str], t: &[&str]) -> Option<String> {
        site(h, t).and_then(|s| s.product)
    }

    #[test]
    fn the_built_in_list_reads_and_holds_the_plan_s_sites() {
        let list = CallSites::fallback();
        assert!(list.version >= 1);
        for host in ["meet.google.com", "zoom.us", "app.zoom.us", "teams.microsoft.com", "teams.live.com", "web.whatsapp.com", "app.slack.com", "discord.com", "whereby.com", "meet.jit.si", "acme.webex.com"] {
            assert!(list.by_host(host).is_some_and(|(s, _)| s.kind == SiteKind::Call), "{host}");
        }
        for host in ["claude.ai", "chatgpt.com", "gemini.google.com", "copilot.microsoft.com", "perplexity.ai"] {
            assert!(list.by_host(host).is_some_and(|(s, _)| s.kind == SiteKind::Ai), "{host}");
        }
        for s in &list.sites {
            if let Some(app) = &s.source_app {
                assert!(crate::detect::classify::SourceApp::from_wire(app).is_some(), "{app}");
            }
            assert_eq!(s.kind == SiteKind::Call, s.name.is_some(), "{}: a calling site has a name, an AI site its host", s.id);
        }
    }

    #[test]
    fn the_assessment_group_is_the_one_list_matched_by_host_and_by_path() {
        let list = CallSites::fallback();
        let group: Vec<&str> = list.sites.iter().filter(|s| s.kind == SiteKind::Assessment).flat_map(|s| s.domains.iter().map(String::as_str)).collect();
        assert_eq!(group, crate::detect::sites::ASSESSMENT, "the file's group and the built-in fallback are the same list");
        for entry in crate::detect::sites::ASSESSMENT {
            let url = format!("https://{entry}/test/42");
            assert!(list.is_assessment(&url), "{entry}");
            let site = tab_site(&list, &crate::detect::hosts_only(&[url]), &[]).unwrap();
            assert!(site.assessment && !site.ai, "{entry}");
        }
        assert!(list.is_assessment("www.hackerrank.com"));
        assert!(list.is_assessment("https://app.codesignal.com/x"));
        // leetcode.com only on its assessment pages.
        assert!(!list.is_assessment("https://leetcode.com/problems/two-sum"));
        assert!(list.is_assessment("https://leetcode.com/assessment"));
        assert!(!list.is_assessment("https://leetcode.com/assessments-blog"));
        assert_eq!(list.assessment_entry("https://leetcode.com/assessment/abc?id=1").as_deref(), Some("leetcode.com/assessment"));
        // An assessment page open beside a call: recording only.
        let both = tab_site(&list, &crate::detect::hosts_only(&["https://meet.google.com/x".to_string(), "https://www.hackerrank.com/test/1".to_string()]), &[]).unwrap();
        assert_eq!((both.host.as_str(), both.assessment), ("hackerrank.com", true));
        let leet = tab_site(&list, &crate::detect::hosts_only(&["https://leetcode.com/assessment/7".to_string()]), &[]).unwrap();
        assert_eq!((leet.host.as_str(), leet.assessment), ("leetcode.com", true));
        assert!(!tab_site(&list, &crate::detect::hosts_only(&["https://leetcode.com/problems/1".to_string()]), &[]).unwrap().assessment);
    }

    #[test]
    fn a_test_page_is_known_by_its_title_alone_each_by_its_own_site() {
        let list = CallSites::fallback();
        for (title, host) in [
            ("Python (Basic) - HackerRank", "hackerrank.com"),
            ("Task 1 - Codility", "codility.com"),
            ("Interview - CoderPad", "coderpad.io"),
            ("CodeSignal | General Coding Assessment", "codesignal.com"),
            ("TestGorilla", "testgorilla.com"),
            ("HireVue", "hirevue.com"),
            ("LeetCode Assessment", "leetcode.com"),
            ("Test - HackerEarth", "hackerearth.com"),
            ("Mercer Mettl", "mettl.com"),
            ("Karat", "karat.com"),
            ("iMocha", "imocha.io"),
            ("Examity", "examity.com"),
            ("ProctorU", "proctoru.com"),
            ("Exam - Honorlock", "honorlock.com"),
        ] {
            let site = tab_site(&list, &[], &[format!("{title} - Google Chrome")]).unwrap_or_else(|| panic!("{title}"));
            assert_eq!((site.host.as_str(), site.assessment), (host, true), "{title}");
        }
        // LeetCode's other pages aren't tests.
        assert!(tab_site(&list, &[], &["Two Sum - LeetCode - Google Chrome".to_string()]).is_none_or(|s| !s.assessment));
    }

    #[test]
    fn a_list_without_test_pages_gets_the_built_in_ones() {
        let built_in = CallSites::fallback();
        let server = CallSites::parse(r#"{"version": 99, "sites": [{"id": "x", "kind": "call", "name": "Example Calls", "domains": ["calls.example"]}]}"#).unwrap();
        let list = with_assessment(server, &built_in);
        assert!(list.is_assessment("https://www.hackerrank.com/test/1"));
        assert_eq!(list.sites[0].id, "x");
        // A list with its own keeps them.
        let own = CallSites::parse(r#"{"version": 99, "sites": [{"id": "t", "kind": "assessment", "domains": ["tests.example"]}]}"#).unwrap();
        let kept = with_assessment(own, &built_in);
        assert!(kept.is_assessment("tests.example") && !kept.is_assessment("hackerrank.com"));
    }

    #[test]
    fn upwork_is_a_calling_site() {
        assert_eq!(product(&["www.upwork.com"], &[]).as_deref(), Some("Upwork"));
    }

    #[test]
    fn a_list_that_doesn_t_read_is_refused_and_bad_sites_are_left_out() {
        assert!(CallSites::parse("not json").is_err());
        let list = CallSites::parse(r#"{"version": 9, "sites": [
            {"id": "a", "kind": "call", "name": "A", "domains": ["a.example"]},
            {"id": "b", "kind": "call", "name": "B", "domains": []},
            {"id": "c", "kind": "call", "name": "C", "domains": ["C.example"]},
            {"id": "d", "kind": "call", "name": "D", "domains": ["d.example/path"]},
            {"id": "e", "kind": "assessment", "domains": ["e.example/test"]},
            {"id": "f", "kind": "something_new", "name": "F", "domains": ["f.example"]}
        ]}"#).unwrap();
        assert_eq!((list.version, list.sites.iter().map(|s| s.id.as_str()).collect::<Vec<_>>()), (9, vec!["a", "e"]), "a path only in the assessment group; a later kind left out");
    }

    #[test]
    fn a_calling_site_is_named_by_its_product_and_kept_by_its_domain() {
        let meet = site(&["meet.google.com"], &[]).unwrap();
        assert_eq!((meet.host.as_str(), meet.product.as_deref(), meet.source_app.as_deref(), meet.ai), ("meet.google.com", Some("Google Meet"), Some("google_meet"), false));
        assert_eq!(site(&["us02web.zoom.us"], &[]).map(|s| (s.host, s.product)), Some(("zoom.us".into(), Some("Zoom".into()))));
        assert_eq!(product(&["app.slack.com"], &[]).as_deref(), Some("Slack"));
        assert_eq!(product(&["acme.webex.com"], &[]).as_deref(), Some("Webex"));
        assert_eq!(product(&["notzoom.us"], &[]), None);
        assert_eq!(product(&["google.com"], &[]), None);
    }

    #[test]
    fn an_ai_site_is_named_by_its_host_and_marked_so() {
        let claude = site(&["claude.ai"], &[]).unwrap();
        assert_eq!((claude.host.as_str(), claude.product.as_deref(), claude.ai), ("claude.ai", None, true));
        // A call beside it in another window is the one using the microphone.
        assert_eq!(product(&["claude.ai", "meet.google.com"], &[]).as_deref(), Some("Google Meet"));
        // By its title, where only titles are read.
        assert_eq!(site(&[], &["New chat - Claude - Google Chrome"]).map(|s| (s.host, s.ai)), Some(("claude.ai".into(), true)));
    }

    #[test]
    fn any_other_site_is_named_by_its_host_only() {
        assert_eq!(site(&["www.example.org"], &[]).map(|s| (s.host, s.product, s.ai)), Some(("example.org".into(), None, false)));
        assert_eq!(site(&["WWW.Example.org."], &[]).map(|s| s.host), Some("example.org".into()));
        assert_eq!(site_host("www.test"), "www.test");
        assert_eq!(site(&["notes.example.org", "www.notes.example.org"], &[]).map(|s| s.host), Some("notes.example.org".into()));
    }

    #[test]
    fn two_windows_on_other_sites_or_nothing_read_name_no_site() {
        assert_eq!(site(&["docs.example.com", "notes.example.org"], &[]), None);
        assert_eq!(site(&[], &[]), None);
        assert_eq!(site(&[""], &[]), None);
        assert_eq!(site(&[], &["Quarterly pricing - Google Chrome"]), None);
    }

    #[test]
    fn a_title_names_a_known_site_only_whole_at_its_start_or_end() {
        assert_eq!(product(&[], &["general (Channel) - Acme - Slack - Google Chrome"]).as_deref(), Some("Slack"));
        assert_eq!(product(&[], &["Discord | #general | Friends - Microsoft\u{200b} Edge"]).as_deref(), Some("Discord"));
        assert_eq!(product(&[], &["Meet - abc-defg-hij - Google Chrome"]).as_deref(), Some("Google Meet"));
        assert_eq!(product(&[], &["Weekly sync | Microsoft Teams"]).as_deref(), Some("Microsoft Teams"));
        assert_eq!(product(&[], &["Slack migration plan - Google Docs - Google Chrome"]), None);
        assert_eq!(product(&[], &["How to use Discord huddles - YouTube"]), None);
        assert_eq!(site(&[], &["Daily - Slack"]).map(|s| s.host), Some("slack.com".into()));
        let list = CallSites::fallback();
        assert_eq!(list.domains_in_titles(&hosts(&["Daily - Slack", "Inbox"])).collect::<Vec<_>>(), ["slack.com"]);
    }

    #[test]
    fn the_newer_of_the_server_s_list_and_the_built_in_one_is_used() {
        let dir = tempfile::tempdir().unwrap();
        assert_eq!(current(dir.path()), CallSites::fallback(), "nothing kept");
        let newer = r#"{"version": 99, "sites": [{"id": "x", "kind": "call", "name": "Example Calls", "domains": ["calls.example"]}]}"#;
        std::fs::write(kept_path(dir.path()), serde_json::to_vec(&Kept { etag: Some("\"v99\"".into()), body: newer.into() }).unwrap()).unwrap();
        assert_eq!(current(dir.path()).sites[0].name.as_deref(), Some("Example Calls"));
        let older = r#"{"version": 0, "sites": [{"id": "x", "kind": "call", "name": "Old", "domains": ["calls.example"]}]}"#;
        std::fs::write(kept_path(dir.path()), serde_json::to_vec(&Kept { etag: None, body: older.into() }).unwrap()).unwrap();
        assert_eq!(current(dir.path()), CallSites::fallback(), "an update ships newer sites before the server is reached");
    }
}
