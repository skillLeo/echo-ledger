//! The names people know apps by (pure). The "Record?" chip and Settings never show a bundle id or a file name: a known
//! app by its own name ("Google Chrome", "WhatsApp"), else the name the system gives it (its bundle's display name on a
//! Mac, its file's description on Windows, read by the caller), else a readable form of its identity
//! ("Softphone.exe" → "Softphone", "com.acme.SoftPhone" → "SoftPhone"). A Mac program with no bundle id, such as a
//! command-line tool, goes by the app it runs inside or its program's own name ([`program_name`]). src/lib/appNames.ts
//! has the same table (appNames.test.ts compares them).

use super::PROTECTED;

/// One known app: its identity, its name, and the `source_app` whose mark the app draws for it (when it has one).
pub struct KnownApp {
    /// A macOS bundle id (matched as a prefix, so its helpers and editions count: `com.google.Chrome.helper`) or a
    /// Windows image name (matched whole), lower case.
    pub id: &'static str,
    pub name: &'static str,
    pub mark: Option<&'static str>,
}

const fn app(id: &'static str, name: &'static str, mark: Option<&'static str>) -> KnownApp {
    KnownApp { id, name, mark }
}

/// The apps EchoLedger names itself, browsers first. A longer id comes before a shorter one it starts with
/// (WhatsApp Business before WhatsApp).
pub const KNOWN_APPS: &[KnownApp] = &[
    app("com.google.chrome", "Google Chrome", None),
    app("chrome.exe", "Google Chrome", None),
    app("com.microsoft.edgemac", "Microsoft Edge", None),
    app("msedge.exe", "Microsoft Edge", None),
    app("com.apple.safari", "Safari", None),
    app("company.thebrowser.browser", "Arc", None),
    app("arc.exe", "Arc", None),
    app("org.mozilla.firefox", "Firefox", None),
    app("firefox.exe", "Firefox", None),
    app("com.brave.browser", "Brave", None),
    app("brave.exe", "Brave", None),
    app("com.operasoftware.opera", "Opera", None),
    app("opera.exe", "Opera", None),
    app("com.vivaldi.vivaldi", "Vivaldi", None),
    app("vivaldi.exe", "Vivaldi", None),
    app("org.chromium.chromium", "Chromium", None),
    app("chromium.exe", "Chromium", None),
    app("net.whatsapp.whatsappsmb", "WhatsApp Business", Some("whatsapp_business")),
    app("net.whatsapp.whatsapp", "WhatsApp", Some("whatsapp")),
    app("desktop.whatsapp", "WhatsApp", Some("whatsapp")),
    app("whatsapp.exe", "WhatsApp", Some("whatsapp")),
    app("whatsapp.root.exe", "WhatsApp", Some("whatsapp")),
    app("us.zoom.xos", "Zoom", Some("zoom")),
    app("zoom.exe", "Zoom", Some("zoom")),
    app("com.microsoft.teams2", "Microsoft Teams", Some("microsoft_teams")),
    app("com.microsoft.teams", "Microsoft Teams", Some("microsoft_teams")),
    app("ms-teams.exe", "Microsoft Teams", Some("microsoft_teams")),
    app("teams.exe", "Microsoft Teams", Some("microsoft_teams")),
    app("com.tinyspeck.slackmacgap", "Slack", Some("slack")),
    app("slack.exe", "Slack", Some("slack")),
    app("ru.keepcoder.telegram", "Telegram", Some("telegram")),
    app("com.tdesktop.telegram", "Telegram", Some("telegram")),
    app("telegram.exe", "Telegram", Some("telegram")),
    app("com.hnc.discord", "Discord", None),
    app("discord.exe", "Discord", None),
    app("com.skype.skype", "Skype", None),
    app("skype.exe", "Skype", None),
    app("org.whispersystems.signal-desktop", "Signal", None),
    app("signal.exe", "Signal", None),
    app("com.facebook.archon", "Messenger", None),
    app("messenger.exe", "Messenger", None),
    app("com.apple.facetime", "FaceTime", None),
    app("cisco-systems.spark", "Webex", None),
    app("com.cisco.webexmeetingsapp", "Webex", None),
    app("webex.exe", "Webex", None),
    app("ciscocollabhost.exe", "Webex", None),
];

/// A macOS bundle id rather than a Windows image name.
fn is_bundle_id(identity: &str) -> bool {
    !identity.to_ascii_lowercase().ends_with(".exe") && identity.contains('.')
}

/// The file name of an image path (`C:\Program Files\Zoom\bin\Zoom.exe` → `Zoom.exe`).
fn file_name(identity: &str) -> &str {
    identity.rsplit(['\\', '/']).next().unwrap_or(identity)
}

/// The known app an identity is (bundle ids by prefix, at a dot; image names whole), any case.
pub fn known_app(identity: &str) -> Option<&'static KnownApp> {
    let id = identity.trim();
    if id.is_empty() {
        return None;
    }
    if is_bundle_id(id) {
        let lower = id.to_ascii_lowercase();
        return KNOWN_APPS.iter().find(|a| !a.id.ends_with(".exe") && lower.strip_prefix(a.id).is_some_and(|rest| rest.is_empty() || rest.starts_with('.')));
    }
    let file = file_name(id).to_ascii_lowercase();
    KNOWN_APPS.iter().find(|a| a.id == file)
}

/// Words a bundle id's parts carry that name no app (`com.acme.softphone.mac` is Softphone).
const NOT_A_NAME: [&str; 8] = ["app", "desktop", "mac", "macos", "osx", "client", "helper", "application"];

/// The first letter in capitals.
fn capitalised(word: &str) -> String {
    let mut chars = word.chars();
    match chars.next() {
        Some(first) => first.to_uppercase().collect::<String>() + chars.as_str(),
        None => String::new(),
    }
}

/// A readable form of an identity nothing else names: an image name without its folder and `.exe`, a bundle id's last
/// part that names something (`com.acme.SoftPhone` → `SoftPhone`, `com.example.my-app` → `My app`), the first letter in
/// capitals. None for a process whose identity can't be read.
pub fn readable_identity(identity: &str) -> Option<String> {
    let id = identity.trim();
    if id.is_empty() || id == PROTECTED {
        return None;
    }
    let word = if is_bundle_id(id) {
        id.split('.').rev().find(|part| !part.is_empty() && !NOT_A_NAME.contains(&part.to_ascii_lowercase().as_str()))?.to_string()
    } else {
        let file = file_name(id);
        let stem = file.len().checked_sub(4).filter(|at| file.is_char_boundary(*at) && file[*at..].eq_ignore_ascii_case(".exe")).map_or(file, |at| &file[..at]);
        stem.to_string()
    };
    let word = word.replace(['-', '_'], " ");
    let word = word.trim();
    (!word.is_empty()).then(|| capitalised(word))
}

/// An app's name for people (pure): the known name, else `system` (the name the system gives it, when the caller could
/// read one that says more than the identity), else its readable identity; None when nothing names it.
pub fn display_name(identity: &str, system: Option<&str>) -> Option<String> {
    if let Some(known) = known_app(identity) {
        return Some(known.name.to_string());
    }
    let system = system.map(str::trim).filter(|s| !s.is_empty() && !s.eq_ignore_ascii_case(identity.trim()));
    system.map(str::to_string).or_else(|| readable_identity(identity))
}

/// What a program with no identity of its own is called (pure; a Mac process Core Audio gives no bundle id, such as a
/// command-line tool), from its file's path: the app it runs inside (`/Applications/Foo Bar.app/Contents/MacOS/foo` →
/// `Foo Bar`, the outermost app), else its file's name (`/usr/local/bin/callsim` → `callsim`). None for an empty path,
/// or a name that reads like a bundle id or an image name, which the prompt never shows.
pub fn program_name(path: &str) -> Option<String> {
    let path = path.trim();
    let app = path.split('/').find_map(|part| part.strip_suffix(".app")).map(str::trim).filter(|name| !name.is_empty());
    let name = app.unwrap_or_else(|| file_name(path).trim());
    let identity_like = name.split('.').count() > 2 || name.to_ascii_lowercase().ends_with(".exe");
    (!name.is_empty() && !identity_like).then(|| name.to_string())
}

/// macOS: WebKit's shared processes (`com.apple.WebKit.GPU`, `.WebContent`), where Safari and every app showing web
/// pages use the microphone. Which app it is for is asked of the system (the process responsible for it); a rule by
/// this name would ignore all of them, so none is offered.
pub fn is_shared_web_process(identity: &str) -> bool {
    identity.trim().to_ascii_lowercase().starts_with("com.apple.webkit.")
}

/// The tables of a Windows file's version resource to read its description from, as `\StringFileInfo\<language><code
/// page>` names them (pure): the ones it lists (`\VarFileInfo\Translation`: pairs of 16-bit words), then US English,
/// as most files have it.
pub fn version_string_tables(translations: &[u16]) -> Vec<String> {
    let mut tables: Vec<String> = translations.as_chunks::<2>().0.iter().map(|[language, page]| format!("{language:04x}{page:04x}")).collect();
    for fallback in ["040904b0", "040904e4"] {
        if !tables.iter().any(|t| t == fallback) {
            tables.push(fallback.to_string());
        }
    }
    tables
}

/// Whether a browser's window titles show a private window (Windows: Edge's "[InPrivate]", Firefox's "Private
/// Browsing", Chrome's and Brave's "(Incognito)" or "(Private)" at the title's end, put there from their accessible
/// name, [`marked_private`]). macOS reads no titles.
pub fn private_window(titles: &[String]) -> bool {
    titles.iter().any(|t| {
        let t = t.trim();
        t.contains("[InPrivate]")
            || t.ends_with("Mozilla Firefox Private Browsing")
            || t.ends_with("(Incognito)")
            || t.ends_with("(Private)")
            || t.ends_with("- Incognito")
            || t.ends_with("- Private")
    })
}

/// Whether a Windows browser's private windows are told by their accessible name (pure): every Chromium-based one
/// (Chrome, Edge, Brave, Opera, Vivaldi, Chromium, Arc). Chrome and Brave keep the marker out of their titles and say it
/// only in the name screen readers read ([`private_by_accessible_name`]); Firefox says it in its title ("Private
/// Browsing").
pub fn private_told_by_name(image: &str) -> bool {
    super::classify::is_browser_image(image) && !image.trim().eq_ignore_ascii_case("firefox.exe")
}

/// Whether a window's accessible name says it is private where its title doesn't (pure). Chrome's and Brave's is the
/// title, then "(Incognito)" or "(Private)" in the person's own language: so a name that ends in words in brackets its
/// title doesn't end in, or that has a marker [`private_window`] knows; a named profile's " - Work" is not. Direction
/// marks are left out of both first (a right-to-left language's name has them). A guest window ("(Guest)") reads as
/// private too: no site is named for it.
pub fn private_by_accessible_name(title: &str, accessible: &str) -> bool {
    let plain = |s: &str| -> String { s.chars().filter(|c| !matches!(c, '\u{200E}' | '\u{200F}' | '\u{202A}'..='\u{202E}' | '\u{2066}'..='\u{2069}')).collect::<String>().trim().to_string() };
    let (title, accessible) = (plain(title), plain(accessible));
    if accessible.is_empty() {
        return false;
    }
    if private_window(std::slice::from_ref(&accessible)) && !private_window(std::slice::from_ref(&title)) {
        return true;
    }
    match bracketed_end(&accessible) {
        Some(group) => !title.ends_with(group),
        None => false,
    }
}

/// The words in brackets a line ends in, brackets and all ("(Incognito)", "\u{FF08}…\u{FF09}"): none when it ends in
/// none, or in empty ones.
fn bracketed_end(line: &str) -> Option<&str> {
    for (open, close) in [('(', ')'), ('\u{FF08}', '\u{FF09}')] {
        if let Some(body) = line.strip_suffix(close)
            && let Some(at) = body.rfind(open)
            && !body[at + open.len_utf8()..].trim().is_empty()
        {
            return Some(&line[at..]);
        }
    }
    None
}

/// What is known of each Chromium window's privacy (Windows, by its handle and process), read from its accessible name
/// (pure but for the read it is given). Fail closed: a window whose name isn't known, because its read ran out of time
/// or failed, counts as private, so its browser names no site and no address bar of it is read.
#[derive(Clone, Debug, Default)]
pub struct WindowPrivacy {
    /// Private once read, and how many reads ran.
    kept: std::collections::HashMap<(isize, u32), (Option<bool>, u8)>,
}

/// How many windows' names one look reads at most (the rest on the next look), as the address bars.
pub const NAMES_PER_LOOK: usize = 8;
/// How many reads a window's name gets; after them it stays private.
pub const NAME_TRIES: u8 = 2;

impl WindowPrivacy {
    /// The windows (handle, pid, title) open now: the closed ones are forgotten (a handle used again is read again),
    /// and the ones to read on this look are returned, [`NAMES_PER_LOOK`] at most.
    pub fn to_read(&mut self, windows: &[(isize, u32, String)]) -> Vec<(isize, u32, String)> {
        self.kept.retain(|key, _| windows.iter().any(|(hwnd, pid, _)| (*hwnd, *pid) == *key));
        windows
            .iter()
            .filter(|(hwnd, pid, _)| match self.kept.get(&(*hwnd, *pid)) {
                None => true,
                Some((None, tries)) => *tries < NAME_TRIES,
                Some((Some(_), _)) => false,
            })
            .take(NAMES_PER_LOOK)
            .cloned()
            .collect()
    }

    /// What a read of `asked` gave: each window's accessible name, or none when the read ran out of time or failed.
    pub fn read(&mut self, asked: &[(isize, u32, String)], names: Option<&[(isize, String)]>) {
        for (hwnd, pid, title) in asked {
            let private = names.and_then(|names| names.iter().find(|(h, _)| h == hwnd)).map(|(_, name)| private_by_accessible_name(title, name));
            let tries = self.kept.get(&(*hwnd, *pid)).map_or(0, |(_, tries)| *tries);
            self.kept.insert((*hwnd, *pid), (private, tries.saturating_add(1)));
        }
    }

    /// Whether this window counts as private: its name says so, or it isn't known (not read yet, or its reads failed).
    pub fn private(&self, hwnd: isize, pid: u32) -> bool {
        !matches!(self.kept.get(&(hwnd, pid)), Some((Some(false), _)))
    }
}

/// A window's title as it is judged (pure): with the private marker when the window counts as private
/// ([`WindowPrivacy::private`]).
pub fn judged_title(title: String, private: bool) -> String {
    if private { marked_private(&title) } else { title }
}

/// A private window's title as every browser's is read ([`private_window`], [`without_private_marker`]): its own, with
/// the marker Chrome's accessible name has in English.
pub fn marked_private(title: &str) -> String {
    format!("{} (Incognito)", title.trim())
}

/// A window's title without its private-window marker (pure), so a test page in a private window is known by its title
/// as in any other: "Task 1 - Codility - Google Chrome (Incognito)" reads "Task 1 - Codility - Google Chrome". Used only
/// to say yes or no to a test page, never to name a site.
pub fn without_private_marker(title: &str) -> String {
    let mut t = title.trim().to_string();
    for marker in [" - [InPrivate]", "[InPrivate] - ", "[InPrivate]"] {
        t = t.replace(marker, "");
    }
    for marker in [" \u{2014} Mozilla Firefox Private Browsing", " - Mozilla Firefox Private Browsing", " (Incognito)", " (Private)", " - Incognito", " - Private"] {
        if let Some(rest) = t.strip_suffix(marker) {
            t = rest.to_string();
        }
    }
    t.trim().to_string()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn known_apps_are_named_as_people_know_them_never_by_bundle_id_or_file_name() {
        for (identity, name) in [
            ("com.google.Chrome", "Google Chrome"),
            ("com.google.Chrome.helper.Renderer", "Google Chrome"),
            ("chrome.exe", "Google Chrome"),
            ("C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe", "Google Chrome"),
            ("com.apple.Safari", "Safari"),
            ("com.microsoft.edgemac", "Microsoft Edge"),
            ("MSEDGE.EXE", "Microsoft Edge"),
            ("company.thebrowser.Browser", "Arc"),
            ("org.mozilla.firefox", "Firefox"),
            ("com.brave.Browser", "Brave"),
            ("net.whatsapp.WhatsApp", "WhatsApp"),
            ("net.whatsapp.WhatsAppSMB", "WhatsApp Business"),
            ("WhatsApp.Root.exe", "WhatsApp"),
            ("us.zoom.xos", "Zoom"),
            ("com.microsoft.teams2", "Microsoft Teams"),
            ("ms-teams.exe", "Microsoft Teams"),
            ("com.tinyspeck.slackmacgap", "Slack"),
        ] {
            assert_eq!(display_name(identity, None).as_deref(), Some(name), "{identity}");
        }
        // The known name wins over the system's (Zoom calls itself "zoom.us" on a Mac).
        assert_eq!(display_name("us.zoom.xos", Some("zoom.us")).as_deref(), Some("Zoom"));
        assert_eq!(known_app("com.tinyspeck.slackmacgap").and_then(|a| a.mark), Some("slack"));
        assert_eq!(known_app("com.google.Chrome").and_then(|a| a.mark), None);
    }

    #[test]
    fn a_prefix_counts_only_at_a_dot() {
        assert!(known_app("com.google.chromecast").is_none());
        assert!(known_app("com.microsoft.teamsx").is_none());
        assert_eq!(known_app("com.microsoft.teams2.helper").map(|a| a.name), Some("Microsoft Teams"));
        // An image name is matched whole, never as a bundle id's prefix.
        assert!(known_app("zoom.exe.bak").is_none());
        assert!(known_app("notzoom.exe").is_none());
    }

    #[test]
    fn a_program_with_no_bundle_id_is_named_by_its_app_or_its_file() {
        // BA-09: a command-line tool holding the microphone was "a protected process" in the first look.
        assert_eq!(program_name("/Users/someone/bin/callsim").as_deref(), Some("callsim"));
        assert_eq!(program_name("/opt/homebrew/Cellar/python@3.12/3.12.4/bin/python3.12").as_deref(), Some("python3.12"));
        assert_eq!(program_name("/Applications/Foo Bar.app/Contents/MacOS/foobar").as_deref(), Some("Foo Bar"));
        assert_eq!(program_name("/Applications/Foo.app/Contents/Frameworks/Foo Helper.app/Contents/MacOS/Foo Helper").as_deref(), Some("Foo"), "the app people know, not its helper");
        // Nothing to say, or a name that reads like an identity: none, so the prompt says "An app".
        for path in ["", "  ", "/", "/usr/bin/", "/usr/libexec/com.example.agent.daemon", "/tmp/tool.exe"] {
            assert_eq!(program_name(path), None, "{path:?}");
        }
        // The prompt takes it as the system's name of a process with no identity, and keeps no rule for it.
        assert_eq!(display_name(PROTECTED, program_name("/Users/someone/bin/callsim").as_deref()).as_deref(), Some("callsim"));
        assert_eq!(display_name(PROTECTED, program_name("").as_deref()), None);
    }

    #[test]
    fn an_unknown_app_takes_the_system_s_name_else_a_readable_identity() {
        assert_eq!(display_name("com.zoiper.zoiper5", Some("Zoiper5")).as_deref(), Some("Zoiper5"));
        assert_eq!(display_name("MicroSIP.exe", Some("MicroSIP softphone")).as_deref(), Some("MicroSIP softphone"));
        // A system name that only repeats the identity says nothing more.
        assert_eq!(display_name("Softphone.exe", Some("Softphone.exe")).as_deref(), Some("Softphone"));
        assert_eq!(display_name("Softphone.exe", Some("  ")).as_deref(), Some("Softphone"));
        assert_eq!(display_name("C:\\Apps\\zoiper5.EXE", None).as_deref(), Some("Zoiper5"));
        assert_eq!(display_name("com.acme.SoftPhone", None).as_deref(), Some("SoftPhone"));
        assert_eq!(display_name("com.acme.softphone.mac", None).as_deref(), Some("Softphone"));
        assert_eq!(display_name("com.example.my-app", None).as_deref(), Some("My app"));
        assert_eq!(display_name(PROTECTED, None), None);
        assert_eq!(display_name(PROTECTED, Some("Helper")).as_deref(), Some("Helper"));
        assert_eq!(display_name("", None), None);
        assert_eq!(readable_identity(".exe"), None);
    }

    #[test]
    fn a_windows_file_s_description_is_read_in_its_own_language_first() {
        assert_eq!(version_string_tables(&[0x0407, 0x04B0]), ["040704b0", "040904b0", "040904e4"]);
        assert_eq!(version_string_tables(&[0x0409, 0x04B0]), ["040904b0", "040904e4"]);
        assert_eq!(version_string_tables(&[]), ["040904b0", "040904e4"]);
        assert_eq!(version_string_tables(&[0x0409]), ["040904b0", "040904e4"], "half a pair is no table");
    }

    #[test]
    fn a_private_window_is_told_by_its_title() {
        let t = |s: &str| vec![s.to_string()];
        assert!(private_window(&t("New tab and 1 more page - [InPrivate] - Microsoft\u{200b} Edge")));
        assert!(private_window(&t("Meet \u{2014} Mozilla Firefox Private Browsing")));
        assert!(private_window(&t("Meet - abc - Google Chrome (Incognito)")));
        assert!(!private_window(&t("How private browsing works - Google Chrome")));
        assert!(!private_window(&t("Meet - abc - Google Chrome")));
        // Without the marker, for a test page's yes or no.
        assert_eq!(without_private_marker("Task 1 - Codility - Google Chrome (Incognito)"), "Task 1 - Codility - Google Chrome");
        assert_eq!(without_private_marker("Task 1 - Codility and 1 more page - [InPrivate] - Microsoft\u{200b} Edge"), "Task 1 - Codility and 1 more page - Microsoft\u{200b} Edge");
        assert_eq!(without_private_marker("HackerRank \u{2014} Mozilla Firefox Private Browsing"), "HackerRank");
        assert_eq!(without_private_marker("Meet - abc - Google Chrome"), "Meet - abc - Google Chrome");
    }

    #[test]
    fn chromium_private_windows_are_told_by_the_name_screen_readers_read() {
        // Windows: Chrome's title is "$1 - Google Chrome" whatever the window; only its accessible name adds the marker
        // (IDS_ACCESSIBLE_INCOGNITO_WINDOW_TITLE_FORMAT, "$1 (Incognito)"), in the person's language.
        for image in ["chrome.exe", "Brave.exe", "msedge.exe", "opera.exe", "vivaldi.exe", "chromium.exe", "arc.exe"] {
            assert!(private_told_by_name(image), "{image}");
        }
        assert!(!private_told_by_name("firefox.exe") && !private_told_by_name("Zoom.exe"), "Firefox's title says it");
        let title = "Meet - abc - Google Chrome";
        assert!(private_by_accessible_name(title, "Meet - abc - Google Chrome (Incognito)"));
        assert!(private_by_accessible_name(title, "Meet - abc - Google Chrome (Inkognito)"), "in German");
        assert!(private_by_accessible_name(title, "Meet - abc - Google Chrome\u{FF08}\u{30B7}\u{30FC}\u{30AF}\u{30EC}\u{30C3}\u{30C8}\u{FF09}"), "in Japanese");
        assert!(private_by_accessible_name("Meet - abc - Brave", "Meet - abc - Brave (Private)"));
        // Urdu or Arabic: direction marks around the words, and a name that need not start with the title as it is.
        assert!(private_by_accessible_name("\u{200F}Meet - abc - Google Chrome", "\u{2067}Meet - abc - Google Chrome\u{2069} (\u{0627}\u{0644}\u{062A}\u{0635}\u{0641}\u{062D} \u{0627}\u{0644}\u{0645}\u{062A}\u{062E}\u{0641}\u{064A})\u{200F}"));
        assert!(private_by_accessible_name(title, "\u{202B}Meet - abc - Google Chrome (\u{0627}\u{0646}\u{06A9}\u{0627}\u{06AF}\u{0646}\u{06CC}\u{0679}\u{0648})\u{202C}"));
        assert!(private_by_accessible_name(title, "Meet - abc - Google Chrome - Work (Incognito)"), "a profile's name before the marker");
        assert!(!private_by_accessible_name(title, title), "a normal window");
        assert!(!private_by_accessible_name(title, "\u{200E}Meet - abc - Google Chrome\u{200E}"), "the same, with direction marks");
        assert!(!private_by_accessible_name(title, "Meet - abc - Google Chrome - Work"), "a named profile");
        assert!(!private_by_accessible_name("Inbox (3) - Google Chrome", "Inbox (3) - Google Chrome"), "brackets inside the title");
        assert!(!private_by_accessible_name("Inbox (3)", "Inbox (3)"), "a title that ends in them itself");
        assert!(!private_by_accessible_name(title, "Meet - abc - Google Chrome ()"));
        assert!(!private_by_accessible_name(title, ""));
        // Edge's title says it itself: the title alone makes it private.
        let edge = "New tab - [InPrivate] - Microsoft\u{200b} Edge";
        assert!(private_window(&[edge.to_string()]) && !private_by_accessible_name(edge, edge));
        // Marked, it reads as private everywhere a title is read, and without the marker as the title again.
        let marked = marked_private(title);
        assert!(private_window(std::slice::from_ref(&marked)));
        assert_eq!(without_private_marker(&marked), title);
    }

    #[test]
    fn a_window_whose_name_isn_t_known_counts_as_private_and_is_read_twice_at_most() {
        let windows = |n: isize| (1..=n).map(|h| (h, 7_u32, format!("Page {h} - Google Chrome"))).collect::<Vec<_>>();
        let mut privacy = WindowPrivacy::default();
        let open = windows(2);
        // Not read yet: private.
        assert!(privacy.private(1, 7) && privacy.private(2, 7));
        let asked = privacy.to_read(&open);
        assert_eq!(asked.len(), 2);
        // The read ran out of time: still private, read once more.
        privacy.read(&asked, None);
        assert!(privacy.private(1, 7) && privacy.private(2, 7));
        let again = privacy.to_read(&open);
        assert_eq!(again.len(), 2);
        // One answers (window 1 normal); window 2's name is missing from the answer: it stays private, and is never read
        // a third time.
        privacy.read(&again, Some(&[(1, "Page 1 - Google Chrome".to_string())]));
        assert!(!privacy.private(1, 7));
        assert!(privacy.private(2, 7));
        assert!(privacy.to_read(&open).is_empty(), "two tries each, then it stays private");
        // A private window's name.
        let mut other = WindowPrivacy::default();
        let asked = other.to_read(&windows(1));
        other.read(&asked, Some(&[(1, "Page 1 - Google Chrome (Incognito)".to_string())]));
        assert!(other.private(1, 7));
        // Closed: forgotten; another process's window with the same handle is read afresh.
        assert_eq!(privacy.to_read(&[(2, 9, "x".into())]).len(), 1);
        // Eight a look at most; the rest on the next look.
        let mut many = WindowPrivacy::default();
        let open = windows(11);
        let first = many.to_read(&open);
        assert_eq!(first.len(), NAMES_PER_LOOK);
        many.read(&first, Some(&first.iter().map(|(h, _, t)| (*h, t.clone())).collect::<Vec<_>>()));
        assert_eq!(many.to_read(&open).iter().map(|(h, _, _)| *h).collect::<Vec<_>>(), [9, 10, 11]);
        assert!(many.private(11, 7), "not read yet");
    }

    #[test]
    fn webkit_s_shared_processes_are_told_apart_from_safari() {
        assert!(is_shared_web_process("com.apple.WebKit.GPU"));
        assert!(is_shared_web_process("com.apple.WebKit.WebContent"));
        assert!(!is_shared_web_process("com.apple.Safari"));
        assert!(!is_shared_web_process("chrome.exe"));
    }
}
