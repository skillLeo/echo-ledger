//! The "Record?" prompt (CA-A6), the pure part: what it says of an app using the microphone that EchoLedger doesn't
//! record by itself, the rules its choices keep, and how long it stays. Names and hosts only: never a bundle id or a
//! file name on screen (`names`), never a page's title or more of its address than the host (`web_calls`).

use super::classify::{self, SourceApp};
use super::decide::{TreeAudio, is_browser_tree};
use super::sites::{self, NEVER, SiteRule, SiteVerdict};
use super::web_calls::{CallSites, TabSite, tab_site};
use super::{PROTECTED, names};

/// How long the prompt stays when nobody answers (the first look, `ca_mic_prompt_v2` off).
pub const ASK_SECONDS: u64 = 8;
/// How long the prompt stays with `ca_mic_prompt_v2` on; going counts as Not now.
pub const PROMPT_SECONDS: u64 = 12;
/// While the pointer is over it (or its menu is open) it stays, at most this long.
pub const ASK_HOLD_MS: u64 = 60_000;
/// Once the pointer leaves it, it stays what it had left, at least this long.
pub const ASK_RESUME_MS: u64 = 2_000;
/// A rule "Always record" keeps outranks the built-in call rules (30, WhatsApp Web 10): the person's choice wins a tie.
pub const ALWAYS_PRIORITY: u8 = 50;
/// Never-record rules use 100 (what stands beside such a site is judged by `sites::match_site`, not by this number).
pub const NEVER_PRIORITY: u8 = 100;

/// What the prompt says of an app using the microphone.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ChipSubject {
    /// The app as people know it ("Google Chrome", "Slack"); None when nothing names it.
    pub app: Option<String>,
    /// A web browser: the prompt names its tab's site, and the browser under it.
    pub browser: bool,
    /// A browser's tab's site, when it can be told.
    pub site: Option<TabSite>,
    /// The `source_app` whose mark the prompt draws (the site's, else a known app's); None draws a neutral one.
    pub mark: Option<String>,
    /// Whether a rule can be kept for it ("Always record", "Never for"): a site that can be told, or an app with an
    /// identity of its own.
    pub can_rule: bool,
    /// A browser showing a test or exam page in any window, a private one's too ([`is_test_page`]): recording only.
    pub test_page: bool,
}

/// What the prompt says of a tree (pure). `system` is the name the system gives its app (a Mac's localizedName, a
/// Windows file's description). A WebKit process nobody could tie to an app (`com.apple.WebKit.GPU`) is a web page in
/// some app: never named by that process, and no rule for it (it would hold for every app's web pages).
pub fn chip_subject(t: &TreeAudio, system: Option<&str>, sites: &CallSites) -> ChipSubject {
    if names::is_shared_web_process(&t.name) {
        let app = system.map(str::trim).filter(|s| !s.is_empty()).map(str::to_string);
        return ChipSubject { app, browser: false, site: None, mark: None, can_rule: false, test_page: false };
    }
    let app = names::display_name(&t.name, system);
    if is_browser_tree(t) {
        // A private window open (its title says so on Windows): which tab uses the microphone can't be told.
        let site = if names::private_window(&t.titles) { None } else { tab_site(sites, &t.urls, &t.titles) };
        let mark = site.as_ref().and_then(|s| s.source_app.clone());
        let test_page = is_test_page(t, sites);
        return ChipSubject { app, browser: true, mark, can_rule: site.is_some(), site, test_page };
    }
    let name = t.name.trim();
    let mark = names::known_app(name).and_then(|a| a.mark).map(str::to_string);
    ChipSubject { app, browser: false, site: None, mark, can_rule: !name.is_empty() && name != PROTECTED, test_page: false }
}

/// The tree the prompt keeps and what it says of it (pure): as [`chip_subject`], but beside a never-record site only the
/// call page the question may name counts (`sites::match_site_but`), so it never names that site as the call, nor a call
/// app that isn't to be recorded (`off`); any other page there is "A website in Google Chrome". No rule is offered: none
/// would start a recording by itself there. A test page in any window still holds the Assistant off.
pub fn asked_page(t: &TreeAudio, rules: &[SiteRule], off: &dyn Fn(&str) -> bool, system: Option<&str>, known: &CallSites) -> (TreeAudio, ChipSubject) {
    let judged = if is_browser_tree(t) { sites::match_site_but(&t.titles, &t.urls, rules, off) } else { SiteVerdict::Unknown };
    let SiteVerdict::Beside { page } = judged else { return (t.clone(), chip_subject(t, system, known)) };
    // A private window open: which page uses the microphone can't be told, so none is named.
    let page = page.filter(|_| !names::private_window(&t.titles));
    let tree = TreeAudio { titles: Vec::new(), urls: page.into_iter().collect(), test_page: is_test_page(t, known), ..t.clone() };
    let chip = ChipSubject { can_rule: false, ..chip_subject(&tree, system, known) };
    (tree, chip)
}

/// Whether a browser tree shows a test or exam page in any of its windows (pure, yes or no only): the browser's own
/// count says so (a Mac's, private windows included, their addresses never read), a tab's host is a test site's, or a
/// window's title names one, a private window's too, its marker taken off ("Task 1 - Codility - Google Chrome
/// (Incognito)"). Then the prompt offers recording only and the Assistant stays off.
pub fn is_test_page(t: &TreeAudio, sites: &CallSites) -> bool {
    if !is_browser_tree(t) {
        return false;
    }
    if t.test_page {
        return true;
    }
    let titles: Vec<String> = t.titles.iter().map(|s| names::without_private_marker(s)).collect();
    tab_site(sites, &hosts_only(&t.urls), &titles).is_some_and(|s| s.assessment)
}

/// The first look (`ca_mic_prompt_v2` off): as before but for names. A browser's site is its tab's host, else its page's
/// title (`site`); its "Always ignore" keeps that host or title, an app's its identity ([`first_look_rule`]).
pub fn first_look(t: &TreeAudio, system: Option<&str>) -> (ChipSubject, Option<String>) {
    let browser = is_browser_tree(t);
    let host = t.urls.iter().find_map(|u| sites::url_host(u));
    let title = t.titles.iter().map(|s| sites::strip_browser_suffix(s).trim().to_string()).find(|s| !s.is_empty());
    let site = if browser { host.or(title) } else { None };
    let name = t.name.trim();
    let can_rule = if browser { site.is_some() } else { !name.is_empty() && name != PROTECTED };
    let app = if names::is_shared_web_process(&t.name) { None } else { names::display_name(&t.name, system) };
    let test_page = is_test_page(t, &super::web_calls::now());
    (ChipSubject { app, browser, site: None, mark: None, can_rule, test_page }, site)
}

/// The rule the first look's "Always ignore" keeps, as it always did: a browser's tab by its host, else its page's
/// title; any other app by its image name or bundle id. None when there is nothing specific to match.
pub fn first_look_rule(id: String, name: &str, browser: bool, host: Option<&str>, title: Option<&str>) -> Option<SiteRule> {
    let mut rule = SiteRule { id, app: NEVER.into(), host: None, title_prefix: None, title_contains: None, title_equals: None, priority: NEVER_PRIORITY, enabled: true, label: None };
    let clean = |v: Option<&str>| v.map(str::trim).filter(|v| !v.is_empty()).map(str::to_string);
    if browser {
        if let Some(host) = clean(host) {
            rule.host = Some(host);
        } else {
            rule.title_contains = Some(clean(title.map(sites::strip_browser_suffix))?);
        }
    } else {
        rule.title_equals = Some(clean(Some(name)).filter(|n| n != PROTECTED)?);
    }
    Some(rule)
}

/// The name a rule for it carries in Settings: a site's product ("Slack"), an app's name ("WhatsApp"); none for a site
/// named by its host (the host says it).
fn rule_label(chip: &ChipSubject) -> Option<String> {
    // A known AI site by its host: its name marks it as the second look's, so it also holds where only titles are read.
    if chip.browser { chip.site.as_ref().and_then(|s| s.product.clone().or_else(|| s.ai.then(|| s.host.clone()))) } else { chip.app.clone() }
}

/// The rule "Never for …" keeps (pure): a browser's tab's site by host (a known site by its domain), never a page's
/// title or address; any other app by its image name or bundle id. None when there is nothing of its own to keep.
pub fn never_rule_for(id: String, name: &str, chip: &ChipSubject) -> Option<SiteRule> {
    rule_for(id, name, chip, NEVER, NEVER_PRIORITY)
}

/// The rule "Always record …" keeps (pure): the same match as [`never_rule_for`], recorded as the site's own app
/// (Google Meet) when the app knows it, else as Other.
pub fn always_rule_for(id: String, name: &str, chip: &ChipSubject) -> Option<SiteRule> {
    let app = chip
        .site
        .as_ref()
        .and_then(|s| s.source_app.as_deref())
        .and_then(SourceApp::from_wire)
        .filter(|a| a.desktop_knows())
        .unwrap_or(SourceApp::Other);
    rule_for(id, name, chip, app.as_str(), ALWAYS_PRIORITY)
}

fn rule_for(id: String, name: &str, chip: &ChipSubject, app: &str, priority: u8) -> Option<SiteRule> {
    if !chip.can_rule {
        return None;
    }
    let mut rule = SiteRule { id, app: app.into(), host: None, title_prefix: None, title_contains: None, title_equals: None, priority, enabled: true, label: rule_label(chip) };
    if chip.browser {
        rule.host = Some(chip.site.as_ref()?.host.clone());
    } else {
        rule.title_equals = Some(Some(name.trim()).filter(|n| !n.is_empty() && *n != PROTECTED)?.to_string());
    }
    Some(rule)
}

/// The same site or app as `rule` (pure): its host, or its app's name, any case.
fn same_target(a: &SiteRule, b: &SiteRule) -> bool {
    let low = |v: &Option<String>| v.as_deref().map(|s| s.trim().to_ascii_lowercase()).filter(|s| !s.is_empty());
    match (low(&a.host), low(&b.host)) {
        (Some(x), Some(y)) => x == y,
        (None, None) => low(&a.title_equals).is_some() && low(&a.title_equals) == low(&b.title_equals),
        _ => false,
    }
}

/// An older never-record rule by a page's title that names the site `rule` keeps (pure): its words are the site's host,
/// its name, or a title the known site goes by ("Never" for "Slack" kept by an older version, then "Always record
/// slack.com").
fn title_names_site(old: &SiteRule, rule: &SiteRule) -> bool {
    let (Some(host), Some(words)) = (rule.host.as_deref(), old.title_contains.as_deref()) else { return false };
    if old.app != NEVER || old.host.is_some() || old.id.starts_with("builtin.") {
        return false;
    }
    let words = words.trim().to_lowercase();
    let sites = super::web_calls::now();
    let titles: Vec<String> = sites.by_host(host).map(|(s, _)| s.titles.iter().map(|t| t.to_lowercase()).collect()).unwrap_or_default();
    words == host.to_lowercase() || rule.label.as_deref().is_some_and(|l| l.to_lowercase() == words) || titles.contains(&words)
}

/// The user's rules once a prompt's choice kept `rule` (pure). One rule a site or app: a rule of the other kind for it
/// goes (Always after Never, or Never after Always). A built-in rule for the same host is switched back on rather than
/// copied when it says the same (Never for claude.ai), and switched off when it says the other. Rules kept by an older
/// version (a page's title, an app ignored by its image name for a browser) stay as they are, but for a Never by a title
/// that names the site now recorded always ([`title_names_site`]).
pub fn with_site_rule(user: &[SiteRule], rule: SiteRule) -> Vec<SiteRule> {
    let never = rule.app == NEVER;
    let builtin = sites::builtin_rules().into_iter().find(|b| same_target(b, &rule));
    let older_title = |r: &SiteRule| !never && title_names_site(r, &rule);
    let mut next: Vec<SiteRule> = user
        .iter()
        .filter(|r| !(same_target(r, &rule) && !r.id.starts_with("builtin.") && (r.app == NEVER) != never))
        .filter(|r| !older_title(r))
        .filter(|r| !(builtin.as_ref().is_some_and(|b| b.id == r.id)))
        .cloned()
        .collect();
    if let Some(b) = builtin {
        if (b.app == NEVER) == never {
            return next; // the built-in says it, switched on again
        }
        next.push(SiteRule { enabled: false, ..b });
    }
    if !next.iter().any(|r| r.enabled && same_target(r, &rule) && (r.app == NEVER) == never) {
        next.push(rule);
    }
    next
}

/// What holds the prompt on the screen: the pointer over it (the click-through poll), its menu open (its page), the
/// Automation permission's dialog open (macOS).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Hold {
    Pointer = 1,
    Menu = 2,
    Dialog = 4,
}

/// When the prompt goes (pure, milliseconds of a steady clock): `seconds` after it shows; held while anything holds it
/// ([`Hold`], at most [`ASK_HOLD_MS`] at a time); once nothing does, what it had left, at least [`ASK_RESUME_MS`].
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct AskClock {
    deadline: u64,
    /// While held: what it had left when the first hold came.
    left: Option<u64>,
    holds: u8,
}

impl AskClock {
    pub fn new(now: u64, seconds: u64) -> Self {
        Self { deadline: now + seconds * 1_000, left: None, holds: 0 }
    }

    /// `why` holds it from `now` (`on`), or no longer does.
    pub fn set(&mut self, now: u64, why: Hold, on: bool) {
        let before = self.holds;
        if on { self.holds |= why as u8 } else { self.holds &= !(why as u8) }
        if before == 0 && self.holds != 0 {
            self.left = Some(self.deadline.saturating_sub(now));
            self.deadline = now + ASK_HOLD_MS;
        } else if before != 0 && self.holds == 0
            && let Some(left) = self.left.take()
        {
            self.deadline = now + left.max(ASK_RESUME_MS);
        }
    }

    /// Whether anything holds it now.
    pub fn held(&self) -> bool {
        self.holds != 0
    }

    /// How long until it goes; None once it is due.
    pub fn left(&self, now: u64) -> Option<u64> {
        (now < self.deadline).then(|| self.deadline - now)
    }
}

/// How often a browser holding the microphone has its tab addresses read again (macOS, Apple Events, the prompt's
/// second look): never every second, as `osascript` starts a process each time.
pub const TAB_READ_EVERY_MS: u64 = 15_000;

/// One read of a browser's tabs: what is kept of the tab in front of each window ([`front_pages`], never more of an address
/// than its host), whether a private window is open (then which tab uses the microphone can't be told, and no site is
/// named), and whether any window, a private one's too, shows a test or exam page (the browser counts them: only the number
/// comes back).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct TabRead {
    pub hosts: Vec<String>,
    pub private_open: bool,
    pub test_open: bool,
}

impl TabRead {
    /// The hosts to judge the browser by: none while a private window is open.
    pub fn hosts_to_use(&self) -> Vec<String> {
        if self.private_open { Vec::new() } else { self.hosts.clone() }
    }

    /// What a tree is judged by after this read: its hosts to use, and whether a test page is open.
    pub fn apply(&self, tree: &mut TreeAudio) {
        tree.urls = self.hosts_to_use();
        tree.test_page = self.test_open;
    }
}

/// What the tab script answered (pure): with `counts_private` its first item is the number of private windows, its
/// second the number of windows (private ones too) on a test or exam page, then the other windows' addresses; else the
/// addresses alone, a test page told by their hosts. Reduced here ([`front_pages`]), so nothing more is ever kept. None
/// when the answer doesn't read.
pub fn tab_read_from(output: &str, counts_private: bool) -> Option<TabRead> {
    let items = sites::parse_osascript_list(output);
    if !counts_private {
        let hosts = front_pages(&items);
        let test_open = hosts.iter().any(|h| sites::is_assessment(h));
        return Some(TabRead { hosts, private_open: false, test_open });
    }
    let [private, tests, urls @ ..] = items.as_slice() else { return None };
    let private = private.trim().parse::<u32>().ok()?;
    let tests = tests.trim().parse::<u32>().ok()?;
    Some(TabRead { hosts: front_pages(urls), private_open: private > 0, test_open: tests > 0 })
}

/// The test and exam pages' words a tab script looks for in each window's address (pure): `://site/` or `.site/` for a
/// site, `://site/path` or `.site/path` for one on a path, from the list's own domains.
pub fn test_page_patterns(sites: &CallSites) -> Vec<String> {
    let mut out = Vec::new();
    for domain in sites.assessment_domains() {
        let domain: String = domain.chars().filter(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '-' | '/')).collect();
        if domain.is_empty() {
            continue;
        }
        let end = if domain.contains('/') { "" } else { "/" };
        out.push(format!("://{domain}{end}"));
        out.push(format!(".{domain}{end}"));
    }
    out
}

/// The tabs last read for each browser holding the microphone, and when (pure but for `read`).
#[derive(Clone, Debug, Default)]
pub struct TabReads {
    kept: std::collections::HashMap<String, (u64, TabRead)>,
    /// The reads that failed in a row for each browser, and when the last one ran.
    failed: std::collections::HashMap<String, (u64, u32)>,
}

/// How many failed reads in a row a browser's tabs get before they wait [`TAB_READ_EVERY_MS`] for the next.
pub const TAB_READ_TRIES: u32 = 2;

impl TabReads {
    /// `bundle`'s tabs at `now`: read again when none were read in time or they are older than [`TAB_READ_EVERY_MS`]. A
    /// read that failed (`None`: not allowed, or too slow) is never kept, and nothing is known meanwhile: it is tried
    /// once more at the next look, then every [`TAB_READ_EVERY_MS`] (each try starts a process and may take a second).
    pub fn get(&mut self, bundle: &str, now: u64, read: impl FnOnce() -> Option<TabRead>) -> TabRead {
        if let Some((at, kept)) = self.kept.get(bundle)
            && now.saturating_sub(*at) < TAB_READ_EVERY_MS
        {
            return kept.clone();
        }
        if let Some((at, tries)) = self.failed.get(bundle)
            && *tries >= TAB_READ_TRIES
            && now.saturating_sub(*at) < TAB_READ_EVERY_MS
        {
            return TabRead::default();
        }
        match read() {
            Some(fresh) => {
                self.failed.remove(bundle);
                self.kept.insert(bundle.to_string(), (now, fresh.clone()));
                fresh
            }
            None => {
                self.kept.remove(bundle);
                let tries = self.failed.get(bundle).map_or(0, |(_, tries)| *tries);
                self.failed.insert(bundle.to_string(), (now, tries + 1));
                TabRead::default()
            }
        }
    }

    /// Forgets the browsers no longer holding the microphone: one that takes it again is read again.
    pub fn keep_only(&mut self, holding: &[&str]) {
        self.kept.retain(|bundle, _| holding.contains(&bundle.as_str()));
        self.failed.retain(|bundle, _| holding.contains(&bundle.as_str()));
    }

    /// Forgets everything (nothing holds the microphone).
    pub fn clear(&mut self) {
        self.kept.clear();
        self.failed.clear();
    }
}

/// The sites of tab addresses (pure): the host of each web page, never the rest of its address; other pages (a new
/// tab, settings, a file) are left out.
pub fn hosts_only(urls: &[String]) -> Vec<String> {
    urls.iter()
        .filter(|u| {
            let scheme = u.trim().split_once("://").map(|(s, _)| s.to_ascii_lowercase());
            // An address bar shows a page without its scheme ("claude.ai/new"); a typed search has a space.
            matches!(scheme.as_deref(), Some("http" | "https")) || (scheme.is_none() && !u.trim().contains(' ') && u.contains('.'))
        })
        // A test or exam page on a site's path keeps the group's own entry ("leetcode.com/assessment"), never the rest.
        .filter_map(|u| super::web_calls::now().assessment_entry(u).or_else(|| sites::url_host(u)))
        .collect()
}

/// The browsers' own pages by their scheme (a new tab, settings, history): no call is in one.
const BROWSER_PAGES: [&str; 17] = [
    "about",
    "arc",
    "bookmarks",
    "brave",
    "chrome",
    "chrome-error",
    "chrome-native",
    "chrome-search",
    "chrome-untrusted",
    "devtools",
    "edge",
    "favorites",
    "history",
    "opera",
    "safari-resource",
    "topsites",
    "vivaldi",
];

/// What is kept of the pages in front of a browser's windows (pure), never more of an address: a web page's host or a test
/// page's own entry; a page without a host by its kind alone ([`sites::FILE`], [`sites::EXTENSION`], [`sites::PAGE`]); one
/// whose address can't be known as [`sites::UNREAD`]. A new tab and the browser's own pages are left out. What it kept reads
/// the same again.
pub fn front_pages(urls: &[String]) -> Vec<String> {
    urls.iter().filter_map(|u| front_page(u.trim())).collect()
}

fn front_page(url: &str) -> Option<String> {
    let kind = |mark: &str| Some(mark.to_string());
    let web = |url: &str| {
        let Some(host) = sites::url_host(url) else { return sites::PAGE.to_string() };
        super::web_calls::now().assessment_entry(url).unwrap_or(host)
    };
    if url.is_empty() {
        return None;
    }
    // Windows' address bar shows a file by its path ("C:/Users/…").
    if url.starts_with(['/', '\\']) || matches!(url.as_bytes(), [drive, b':', b'/' | b'\\', ..] if drive.is_ascii_alphabetic()) {
        return kind(sites::FILE);
    }
    let scheme = url.split_once(':').map(|(s, rest)| (s.to_ascii_lowercase(), rest)).filter(|(s, rest)| {
        let named = s.bytes().all(|b| b.is_ascii_alphanumeric() || matches!(b, b'+' | b'-' | b'.'));
        (named && rest.starts_with("//")) || ["about", "blob", "data", "view-source"].contains(&s.as_str())
    });
    let Some((scheme, rest)) = scheme else {
        // An address bar shows a page without its scheme ("claude.ai/new"); words being typed there hide the page's address.
        return if url.contains('.') && !url.contains(' ') { Some(web(&format!("https://{url}"))) } else { kind(sites::UNREAD) };
    };
    match scheme.as_str() {
        "http" | "https" => Some(web(url)),
        "file" => kind(sites::FILE),
        "unread" => kind(sites::UNREAD),
        "about" if rest.starts_with("blank") => kind(sites::UNREAD),
        s if s.ends_with("extension") => kind(sites::EXTENSION),
        s if BROWSER_PAGES.contains(&s) => None,
        _ => kind(sites::PAGE),
    }
}

/// macOS: the trees of WebKit's shared processes (`com.apple.WebKit.GPU`) named by the app each works for (`owner`,
/// the app macOS says is responsible for it: Safari for its tabs), so a Safari tab is judged as a browser by its site;
/// two trees of one app become one, under the first pid seen (pure). A tree nobody could tie to an app keeps its
/// process's name.
pub fn name_web_processes(trees: Vec<TreeAudio>, owner: impl Fn(u32) -> Option<String>) -> Vec<TreeAudio> {
    let mut out: Vec<TreeAudio> = Vec::new();
    for mut t in trees {
        if names::is_shared_web_process(&t.name)
            && let Some(bundle) = owner(t.root_pid).filter(|b| !b.trim().is_empty())
        {
            t.name = classify::app_bundle_id(&bundle).to_string();
        }
        match out.iter_mut().find(|o| o.name == t.name && o.name != PROTECTED && !names::is_shared_web_process(&o.name)) {
            // The first pid seen for the app stays its root (the one its state is kept under).
            Some(o) => {
                o.capture_active |= t.capture_active;
                o.render_active |= t.render_active;
                o.titles.extend(t.titles);
                o.urls.extend(t.urls);
                o.test_page |= t.test_page;
            }
            None => out.push(t),
        }
    }
    out.sort_by_key(|t| t.root_pid);
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::detect::decide::{IgnoreReason, Verdict, decide};

    fn tree(name: &str, urls: &[&str], titles: &[&str]) -> TreeAudio {
        TreeAudio {
            root_pid: 4_200,
            name: name.into(),
            pfn: None,
            capture_active: true,
            render_active: true,
            titles: titles.iter().map(|t| t.to_string()).collect(),
            urls: hosts_only(&urls.iter().map(|u| u.to_string()).collect::<Vec<_>>()),
            test_page: false,
        }
    }

    fn subject(t: &TreeAudio, system: Option<&str>) -> ChipSubject {
        chip_subject(t, system, &CallSites::fallback())
    }

    fn rule(t: &TreeAudio, always: bool) -> Option<SiteRule> {
        let chip = subject(t, None);
        let id = "6c1d2e3f-4a5b-4c6d-8e7f-8091a2b3c4d5".to_string();
        if always { always_rule_for(id, &t.name, &chip) } else { never_rule_for(id, &t.name, &chip) }
    }

    fn host(h: &str, app: &str) -> SiteRule {
        SiteRule { id: format!("id-{h}-{app}"), app: app.into(), host: Some(h.into()), title_prefix: None, title_contains: None, title_equals: None, priority: 100, enabled: true, label: None }
    }

    #[test]
    fn a_browser_is_named_by_its_tab_s_site_and_never_by_its_bundle_id() {
        let claude = subject(&tree("com.google.Chrome", &["https://claude.ai/chat/0b9e?model=x"], &[]), None);
        assert_eq!((claude.app.as_deref(), claude.browser, claude.site.as_ref().map(|s| (s.host.as_str(), s.ai)), claude.can_rule), (Some("Google Chrome"), true, Some(("claude.ai", true)), true));
        let meet = subject(&tree("com.google.Chrome", &["https://meet.google.com/abc-defg-hij"], &[]), None);
        assert_eq!((meet.site.as_ref().and_then(|s| s.product.as_deref()), meet.mark.as_deref()), (Some("Google Meet"), Some("google_meet")));
        let unknown = subject(&tree("com.google.Chrome", &[], &[]), None);
        assert_eq!((unknown.app.as_deref(), unknown.site, unknown.can_rule), (Some("Google Chrome"), None, false));
    }

    #[test]
    fn an_app_is_named_as_people_know_it() {
        let slack = subject(&tree("com.tinyspeck.slackmacgap", &[], &[]), Some("Slack"));
        assert_eq!((slack.app.as_deref(), slack.browser, slack.mark.as_deref(), slack.can_rule), (Some("Slack"), false, Some("slack"), true));
        assert_eq!(subject(&tree("Softphone.exe", &[], &[]), Some("Acme Softphone")).app.as_deref(), Some("Acme Softphone"));
        let protected = subject(&tree(PROTECTED, &[], &[]), None);
        assert_eq!((protected.app, protected.can_rule), (None, false));
        let webkit = subject(&tree("com.apple.WebKit.GPU", &[], &[]), None);
        assert_eq!((webkit.app, webkit.can_rule), (None, false), "never named by WebKit's process, never a rule for every app");
    }

    #[test]
    fn rules_keep_a_site_by_host_or_an_app_by_its_identity_never_a_title() {
        let never = rule(&tree("com.google.Chrome", &["https://claude.ai/new"], &[]), false).unwrap();
        assert_eq!((never.app.as_str(), never.host.as_deref(), never.title_contains.as_deref(), never.priority, never.label.as_deref()), ("never", Some("claude.ai"), None, 100, Some("claude.ai")));
        let always = rule(&tree("com.google.Chrome", &["https://meet.google.com/abc"], &[]), true).unwrap();
        assert_eq!((always.app.as_str(), always.host.as_deref(), always.priority, always.label.as_deref()), ("google_meet", Some("meet.google.com"), 50, Some("Google Meet")));
        // A site the app has no source for records as Other.
        assert_eq!(rule(&tree("chrome.exe", &[], &["Room - Whereby"]), true).map(|r| (r.app, r.host)), Some(("other".into(), Some("whereby.com".into()))));
        let app = rule(&tree("net.whatsapp.WhatsApp", &[], &[]), false).unwrap();
        assert_eq!((app.title_equals.as_deref(), app.label.as_deref()), (Some("net.whatsapp.WhatsApp"), Some("WhatsApp")));
        let softphone = rule(&tree("Softphone.exe", &[], &[]), true).unwrap();
        assert_eq!((softphone.app.as_str(), softphone.title_equals.as_deref()), ("other", Some("Softphone.exe")));
        assert_eq!(rule(&tree("com.google.Chrome", &[], &["Voice memo studio - Google Chrome"]), false), None, "a title is not a site");
        assert_eq!(rule(&tree(PROTECTED, &[], &[]), true), None);
    }

    #[test]
    fn what_a_rule_keeps_decides_the_next_time() {
        let tab = tree("com.google.Chrome", &["https://example.org/room/1"], &[]);
        let always = rule(&tab, true).unwrap();
        assert_eq!(decide(&tab, std::slice::from_ref(&always), true, true), Verdict::Record(SourceApp::Other));
        let never = rule(&tab, false).unwrap();
        assert_eq!(decide(&tab, std::slice::from_ref(&never), true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
        // Only that site.
        assert_eq!(decide(&tree("com.google.Chrome", &["https://other.example/x"], &[]), &[always], true, true), Verdict::Ask);
        // An app recorded always, by its identity.
        let softphone = tree("Softphone.exe", &[], &[]);
        let always_app = rule(&softphone, true).unwrap();
        assert_eq!(decide(&softphone, &[always_app], true, true), Verdict::Record(SourceApp::Other));
    }

    #[test]
    fn one_rule_a_site_and_a_built_in_is_switched_rather_than_copied() {
        let once = with_site_rule(&[], host("example.org", NEVER));
        assert_eq!(once.len(), 1);
        assert_eq!(with_site_rule(&once, host("EXAMPLE.org", NEVER)), once, "the same host once");
        // Always after Never: the Never goes.
        let flipped = with_site_rule(&once, host("example.org", "other"));
        assert_eq!(flipped.iter().map(|r| r.app.as_str()).collect::<Vec<_>>(), ["other"]);
        // claude.ai is a built-in never-record site: Never switches it back on; Always switches it off.
        let builtin = sites::builtin_rules().into_iter().find(|r| r.id == "builtin.never_claude").unwrap();
        let off = SiteRule { enabled: false, ..builtin.clone() };
        assert_eq!(with_site_rule(std::slice::from_ref(&off), host("claude.ai", NEVER)), Vec::<SiteRule>::new());
        let always = with_site_rule(&[], host("claude.ai", "other"));
        assert_eq!(always, vec![off.clone(), host("claude.ai", "other")]);
        let tab = tree("com.google.Chrome", &["https://claude.ai/new"], &[]);
        assert_eq!(decide(&tab, &always, true, true), Verdict::Record(SourceApp::Other), "the person's Always wins");
        assert_eq!(decide(&tab, &with_site_rule(&always, host("claude.ai", NEVER)), true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
        // Rules kept by an older version stay as they were.
        let legacy = SiteRule { host: None, title_equals: Some("chrome.exe".into()), ..host("x", NEVER) };
        assert_eq!(with_site_rule(std::slice::from_ref(&legacy), host("example.org", NEVER))[0], legacy);
    }

    #[test]
    fn the_first_look_changes_only_names() {
        // A tab whose address isn't read: its page's title, as before, and its rule by that title.
        let tab = tree("chrome.exe", &[], &["Voice memo studio - Google Chrome"]);
        let (chip, site) = first_look(&tab, None);
        assert_eq!((chip.app.as_deref(), chip.browser, site.as_deref(), chip.can_rule), (Some("Google Chrome"), true, Some("Voice memo studio"), true));
        let rule = first_look_rule("r".into(), &tab.name, true, None, Some("Voice memo studio - Google Chrome")).unwrap();
        assert_eq!((rule.host.as_deref(), rule.title_contains.as_deref(), rule.label.as_deref()), (None, Some("Voice memo studio"), None));
        // A Mac's raw tab address: its host.
        let mac = TreeAudio { urls: vec!["https://notes.example.test/a?b".into()], ..tree("com.google.Chrome", &[], &[]) };
        assert_eq!(first_look(&mac, None).1.as_deref(), Some("notes.example.test"));
        // An app by its name, never its bundle id; a protected process has nothing to keep.
        assert_eq!(first_look(&tree("com.zoiper.zoiper5", &[], &[]), None).0.app.as_deref(), Some("Zoiper5"));
        assert_eq!(first_look_rule("r".into(), PROTECTED, false, None, None), None);
        assert_eq!(first_look_rule("r".into(), "chrome.exe", true, None, Some("  ")), None);
    }

    #[test]
    fn always_record_drops_an_older_never_by_the_same_site_s_title() {
        let by_title = |words: &str| SiteRule { host: None, title_contains: Some(words.into()), ..host("x", NEVER) };
        let slack = SiteRule { label: Some("Slack".into()), ..host("slack.com", "other") };
        for words in ["Slack", "slack.com"] {
            assert_eq!(with_site_rule(&[by_title(words)], slack.clone()), vec![slack.clone()], "{words}");
        }
        // Another page's title stays; a Never added keeps it too.
        let memo = by_title("Voice memo studio");
        assert_eq!(with_site_rule(std::slice::from_ref(&memo), slack.clone()), vec![memo.clone(), slack]);
        assert_eq!(with_site_rule(&[by_title("Slack")], host("slack.com", NEVER)).len(), 2);
    }

    #[test]
    fn the_prompt_stays_while_anything_holds_it_then_counts_on() {
        let mut clock = AskClock::new(1_000, ASK_SECONDS);
        assert_eq!(clock.left(1_000), Some(8_000));
        assert_eq!(clock.left(9_000), None);
        assert_eq!(AskClock::new(0, PROMPT_SECONDS).left(11_999), Some(1));
        // The pointer over it at 5 s (3 s left): it stays.
        let mut held = AskClock::new(0, ASK_SECONDS);
        held.set(5_000, Hold::Pointer, true);
        assert!(held.held());
        assert_eq!(held.left(30_000), Some(ASK_HOLD_MS - 25_000));
        // Its menu opens, the pointer leaves: still held; the menu closes: the 3 s it had left.
        held.set(31_000, Hold::Menu, true);
        held.set(32_000, Hold::Pointer, false);
        assert!(held.held());
        assert_eq!(held.left(32_000), Some(ASK_HOLD_MS - 27_000), "the first hold's minute");
        held.set(40_000, Hold::Menu, false);
        assert_eq!(held.left(40_000), Some(3_000));
        // The Automation dialog open longer than the prompt's 12 s, then refused: still there, its time left after.
        let mut dialog = AskClock::new(0, PROMPT_SECONDS);
        dialog.set(5_000, Hold::Dialog, true);
        assert!(dialog.left(25_000).is_some(), "held past its 12 s");
        dialog.set(25_000, Hold::Dialog, false);
        assert_eq!(dialog.left(25_000), Some(7_000));
        // The Automation dialog open in its last moment: at least 2 s once it is answered.
        clock.set(8_900, Hold::Dialog, true);
        clock.set(9_500, Hold::Dialog, false);
        assert_eq!(clock.left(9_500), Some(ASK_RESUME_MS));
        // Never more than a minute under one hold; letting go of what never held changes nothing.
        let mut resting = AskClock::new(0, ASK_SECONDS);
        resting.set(1_000, Hold::Pointer, true);
        assert_eq!(resting.left(1_000 + ASK_HOLD_MS), None);
        let mut plain = AskClock::new(0, ASK_SECONDS);
        plain.set(2_000, Hold::Menu, false);
        assert_eq!(plain.left(2_000), Some(6_000));
    }

    #[test]
    fn a_browser_s_tabs_are_read_at_most_every_15_s_while_it_holds_the_microphone() {
        let meet = || Some(TabRead { hosts: vec!["meet.google.com".into()], ..TabRead::default() });
        let mut reads = TabReads::default();
        let mut count = 0;
        for second in 0..30u64 {
            reads.get("com.google.Chrome", second * 1_000, || {
                count += 1;
                meet()
            });
        }
        assert_eq!(count, 2, "at 0 s and 15 s, not 30 times");
        // It lets go (or nothing holds the microphone) and takes it again at once: read again, never the old site.
        reads.keep_only(&[]);
        let now = reads.get("com.google.Chrome", 31_000, || Some(TabRead { hosts: vec!["claude.ai".into()], ..TabRead::default() }));
        assert_eq!(now.hosts_to_use(), ["claude.ai"]);
        reads.clear();
        assert_eq!(reads.get("com.google.Chrome", 32_000, || None), TabRead::default());
    }

    #[test]
    fn a_failed_read_is_tried_once_more_then_waits_15_s_and_a_good_one_starts_afresh() {
        // Not allowed or too slow (each try is a process and up to a second): tried once more at the next look, then
        // not again for 15 s, nothing known meanwhile.
        let mut reads = TabReads::default();
        let mut tries = Vec::new();
        for second in 0..40u64 {
            let read = reads.get("com.google.Chrome", second * 1_000, || {
                tries.push(second);
                None
            });
            assert_eq!(read, TabRead::default());
        }
        assert_eq!(tries, [0, 1, 16, 31], "twice, then every 15 s");
        // A read that answers is kept as before, and a later failure gets its two tries again.
        let meet = || Some(TabRead { hosts: vec!["meet.google.com".into()], ..TabRead::default() });
        assert_eq!(reads.get("com.google.Chrome", 46_000, meet).hosts_to_use(), ["meet.google.com"]);
        let mut again = Vec::new();
        for second in 61..64u64 {
            reads.get("com.google.Chrome", second * 1_000, || {
                again.push(second);
                None
            });
        }
        assert_eq!(again, [61, 62]);
        // A browser that lets go and takes the microphone again is read at once.
        reads.keep_only(&[]);
        let mut asked = false;
        reads.get("com.google.Chrome", 63_000, || {
            asked = true;
            meet()
        });
        assert!(asked);
        // Each browser keeps its own tries.
        let mut safari = false;
        reads.get("com.apple.Safari", 63_000, || {
            safari = true;
            None
        });
        assert!(safari);
    }

    #[test]
    fn a_private_window_open_names_no_site_and_only_hosts_are_kept() {
        // An unrelated private window: one private, no test page.
        let read = tab_read_from("1, 0, https://meet.google.com/abc-defg?authuser=x, https://docs.example.com/d/1", true).unwrap();
        assert_eq!(read, TabRead { hosts: vec!["meet.google.com".into(), "docs.example.com".into()], private_open: true, test_open: false });
        assert!(read.hosts_to_use().is_empty(), "which tab uses the microphone can't be told");
        let normal = tab_read_from("0, 0, https://meet.google.com/abc", true).unwrap();
        assert_eq!(normal.hosts_to_use(), ["meet.google.com"]);
        assert_eq!(tab_read_from("0, 0", true).unwrap(), TabRead::default());
        // Safari and Arc can't say: their addresses alone, hosts only, a test page by its host.
        assert_eq!(tab_read_from("https://claude.ai/chat/1?x=2, missing value", false).unwrap().hosts, ["claude.ai"]);
        assert!(tab_read_from("https://www.hackerrank.com/test/1", false).unwrap().test_open);
        assert_eq!(tab_read_from("not a count, 0, https://a.example", true), None);
        assert_eq!(tab_read_from("1", true), None, "both counts or nothing");
        // The chip then says "A website in Google Chrome", with no rule, and the Assistant stays offered.
        let mut tab = tree("com.google.Chrome", &[], &[]);
        read.apply(&mut tab);
        let chip = subject(&tab, None);
        assert_eq!((chip.site, chip.can_rule, chip.test_page), (None, false, false));
    }

    #[test]
    fn a_test_page_in_a_private_window_is_told_by_a_count_and_keeps_the_assistant_off() {
        // A Mac read: one private window, one window (that one) on a test site; nothing of its address comes back.
        let read = tab_read_from("1, 1, https://meet.google.com/abc", true).unwrap();
        assert_eq!(read, TabRead { hosts: vec!["meet.google.com".into()], private_open: true, test_open: true });
        let mut tab = tree("com.google.Chrome", &[], &[]);
        read.apply(&mut tab);
        let chip = subject(&tab, None);
        assert_eq!((chip.site, chip.can_rule, chip.test_page), (None, false, true), "a website, recording only");
        // A normal window on a test site while another window is private: the same.
        let beside = tab_read_from("1, 1", true).unwrap();
        assert!(beside.test_open && beside.hosts_to_use().is_empty());
        // Windows: a test page's title in an Incognito window, as a yes or no.
        let titled = tree("chrome.exe", &[], &["Task 1 - Codility - Google Chrome (Incognito)"]);
        let chip = subject(&titled, None);
        assert_eq!((chip.site, chip.can_rule, chip.test_page), (None, false, true));
        assert!(is_test_page(&titled, &CallSites::fallback()));
        // An unrelated Incognito window: no test page, the Assistant allowed.
        let other = tree("chrome.exe", &[], &["Meet - abc - Google Chrome (Incognito)"]);
        let chip = subject(&other, None);
        assert_eq!((chip.site, chip.test_page), (None, false));
        // The words the script looks for: each test site's own, from the list.
        let patterns = test_page_patterns(&CallSites::fallback());
        assert!(patterns.contains(&"://hackerrank.com/".to_string()) && patterns.contains(&".hackerrank.com/".to_string()));
        assert!(patterns.contains(&"://leetcode.com/assessment".to_string()) && !patterns.iter().any(|p| p.contains("meet.google.com")));
    }

    #[test]
    fn only_the_host_of_an_address_is_kept() {
        let urls: Vec<String> = ["https://meet.google.com/abc?authuser=someone@example.com", "chrome://newtab/", "about:blank", "HTTP://Example.org:8080/a#b", "file:///Users/x/notes.html", "claude.ai/new", "how to record calls"]
            .iter()
            .map(|u| u.to_string())
            .collect();
        assert_eq!(hosts_only(&urls), ["meet.google.com", "example.org", "claude.ai"]);
    }

    #[test]
    fn safari_s_tab_is_safari_s_and_judged_by_its_site() {
        let gpu = TreeAudio { root_pid: 900, ..tree("com.apple.WebKit.GPU", &[], &[]) };
        let content = TreeAudio { root_pid: 950, render_active: false, ..tree("com.apple.WebKit.WebContent", &[], &[]) };
        let mail = TreeAudio { root_pid: 990, ..tree("com.apple.WebKit.GPU", &[], &[]) };
        let owner = |pid: u32| match pid {
            900 | 950 => Some("com.apple.Safari".to_string()),
            990 => Some("com.apple.mail".to_string()),
            _ => None,
        };
        let named = name_web_processes(vec![gpu.clone(), content, mail], owner);
        assert_eq!(named.iter().map(|t| (t.root_pid, t.name.as_str())).collect::<Vec<_>>(), [(900, "com.apple.Safari"), (990, "com.apple.mail")]);
        assert!(is_browser_tree(&named[0]));
        // With Safari's tab address read (Teams web), its built-in rule records it.
        let teams = TreeAudio { urls: hosts_only(&["https://teams.microsoft.com/v2/".to_string()]), ..named[0].clone() };
        assert_eq!(decide(&teams, &[], true, true), Verdict::Record(SourceApp::MicrosoftTeams));
        // Nobody tied to it: kept as it is.
        assert_eq!(name_web_processes(vec![gpu], |_| None)[0].name, "com.apple.WebKit.GPU");
    }

    /// A browser's windows as the loop keeps them ([`front_pages`]).
    fn pages(name: &str, urls: &[&str], titles: &[&str]) -> TreeAudio {
        TreeAudio { urls: front_pages(&urls.iter().map(|u| u.to_string()).collect::<Vec<_>>()), ..tree(name, &[], titles) }
    }

    #[test]
    fn a_page_in_front_is_kept_by_its_host_or_its_kind_and_never_by_more() {
        let kept = [
            ("https://meet.google.com/abc-defg-hij?authuser=james", Some("meet.google.com")),
            ("meet.google.com/abc-defg-hij", Some("meet.google.com")),
            ("https://us02web.zoom.us/wc/81234567890/join?pwd=x", Some("us02web.zoom.us")),
            ("https://claude.ai/chat/james", Some("claude.ai")),
            ("claude.ai/login?returnTo=https://example.com/james", Some("claude.ai")),
            ("https://leetcode.com/assessment/81234567890", Some("leetcode.com/assessment")),
            ("file:///Users/x/james.html", Some(sites::FILE)),
            ("C:/Users/x/james.html", Some(sites::FILE)),
            (r"\\server\share\james.html", Some(sites::FILE)),
            ("chrome-extension://abcdefghijklmnop/james.html", Some(sites::EXTENSION)),
            ("moz-extension://0b9e/james.html", Some(sites::EXTENSION)),
            ("blob:https://example.com/james", Some(sites::PAGE)),
            ("about:blank", Some(sites::UNREAD)),
            ("weather in james town", Some(sites::UNREAD)),
            ("chrome://newtab/", None),
            ("edge://settings/", None),
            ("about:newtab", None),
            ("favorites://", None),
            ("", None),
        ];
        for (url, wanted) in kept {
            let once = front_pages(&[url.to_string()]);
            assert_eq!(once.first().map(String::as_str), wanted, "{url}");
            assert_eq!(front_pages(&once), once, "read again: {url}");
            assert!(!once.iter().any(|p| ["james", "Users", "abc-defg", "81234567890"].iter().any(|more| p.contains(more))), "{once:?}");
        }
    }

    #[test]
    fn a_running_meeting_is_kept_by_its_host_alone() {
        let urls = ["https://meet.google.com/abc-defg-hij?authuser=1", "https://app.zoom.us/wc/join/81234567890", "https://us02web.zoom.us/wc/81234567890/join?pwd=x"];
        let hosts = ["meet.google.com", "app.zoom.us", "us02web.zoom.us"];
        // The tabs of a Mac's browser, and Windows' address bars.
        assert_eq!(tab_read_from(&format!("0, 0, {}", urls.join(", ")), true).unwrap().hosts, hosts);
        assert_eq!(front_pages(&urls.map(|u| u.trim_start_matches("https://").to_string())), hosts);
    }

    #[test]
    fn a_file_in_front_beside_claude_is_asked_about_and_never_named() {
        let read = tab_read_from("0, 0, https://claude.ai/new, file:///Users/x/james.html", true).unwrap();
        assert_eq!(read.hosts, ["claude.ai", sites::FILE]);
        let mut t = tree("com.google.Chrome", &[], &[]);
        read.apply(&mut t);
        assert_eq!(decide(&t, &[], true, true), Verdict::Ask);
        let (kept, chip) = asked_page(&t, &[], &|_: &str| false, None, &CallSites::fallback());
        assert_eq!((chip.app.as_deref(), chip.browser, chip.site, chip.mark, chip.can_rule), (Some("Google Chrome"), true, None, None, false));
        assert!(kept.urls.is_empty() && kept.titles.is_empty(), "{kept:?}");
    }

    #[test]
    fn the_question_never_names_the_never_record_site_beside_a_call() {
        let known = CallSites::fallback();
        let asked = |t: &TreeAudio, rules: &[SiteRule], off: &str| {
            let (kept, chip) = asked_page(t, rules, &|app: &str| app == off, None, &known);
            assert!(!kept.urls.iter().chain(&kept.titles).any(|s| s.to_lowercase().contains("claude") || s.contains("private.example.test")), "{kept:?}");
            // No rule is offered there: none would start a recording by itself.
            assert_eq!((chip.app.as_deref(), chip.browser, chip.can_rule), (Some("Google Chrome"), true, false));
            (kept, chip)
        };
        // A calling site known by its address: named.
        for t in [pages("com.google.Chrome", &["claude.ai", "app.slack.com"], &[]), pages("chrome.exe", &["claude.ai", "app.slack.com"], &["New chat - Claude - Google Chrome", "Standup - Slack - Google Chrome"])] {
            let (_, chip) = asked(&t, &[], "");
            assert_eq!((chip.site.as_ref().and_then(|s| s.product.as_deref()), chip.test_page), (Some("Slack"), false));
        }
        // Beside the person's own site, and a meeting that runs.
        let (_, chip) = asked(&pages("com.google.Chrome", &["private.example.test", "https://meet.google.com/abc-defg-hij"], &[]), &[host("private.example.test", NEVER)], "");
        assert_eq!(chip.site.and_then(|s| s.product).as_deref(), Some("Google Meet"));
        // A page nobody knows, a title that speaks of a call, an app that isn't to be recorded: none is named, in the first
        // look too.
        for (t, off) in [
            (pages("com.google.Chrome", &["claude.ai", "calls.example.test"], &[]), ""),
            (pages("com.google.Chrome", &["claude.ai", "file:///Users/x/james.html", "web.whatsapp.com"], &[]), "whatsapp_web"),
            (pages("chrome.exe", &[], &["ChatGPT - Google Chrome", "WhatsApp tips - YouTube - Google Chrome"]), ""),
        ] {
            let (kept, chip) = asked(&t, &[], off);
            assert_eq!((chip.site, chip.mark), (None, None));
            let (first, site) = first_look(&kept, None);
            assert_eq!((site, first.can_rule), (None, false));
        }
    }

    #[test]
    fn a_test_page_and_a_private_window_keep_their_own_rules_beside_a_never_record_site() {
        let known = CallSites::fallback();
        let asked = |t: &TreeAudio| asked_page(t, &[], &|_: &str| false, None, &known);
        // A test page: recording only, never the Assistant; it isn't a call's page, so it isn't named beside Claude.
        let (kept, chip) = asked(&pages("com.google.Chrome", &["claude.ai", "app.codility.com"], &[]));
        assert_eq!((chip.test_page, kept.test_page, chip.site, chip.can_rule), (true, true, None, false));
        // The browser's own count, no address read.
        let counted = TreeAudio { test_page: true, ..pages("com.google.Chrome", &["claude.ai", "calls.example.test"], &[]) };
        assert!(asked(&counted).1.test_page);
        // A private window: nothing is named, as without the never-record site.
        let private = tree("chrome.exe", &[], &["ChatGPT - Google Chrome (Incognito)", "Standup - Slack - Google Chrome"]);
        let (_, chip) = asked(&private);
        assert_eq!((chip.site, chip.can_rule), (None, false));
        // No never-record site in front, or nothing else: as before.
        for t in [tree("com.google.Chrome", &["calls.example.test"], &[]), tree("com.google.Chrome", &["claude.ai"], &[]), tree("Softphone.exe", &[], &[])] {
            assert_eq!(asked(&t), (t.clone(), chip_subject(&t, None, &known)));
        }
    }
}
