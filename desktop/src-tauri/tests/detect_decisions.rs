//! Call detection: a call is two-way audio in one application tree; browsers are judged by the site they show; the
//! label is decided once at start (plan A1.1-A1.9). Everything here is pure: trees are built by hand.

use desktop_lib::detect::classify::SourceApp;
use desktop_lib::call_rules::Policy;
use desktop_lib::detect::decide::{
    ASK_AGAIN_AFTER_MS, AskTracker, CallTracker, IgnoreReason, TreeAudio, Verdict, apply_call_rules, decide, identify, pick_candidate,
};
use desktop_lib::net::models::{CallRule, CallRules};
use desktop_lib::detect::sites::{
    SiteRule, SiteVerdict, UNREAD, builtin_rules, match_site, parse_osascript_list, strip_browser_suffix, url_host,
};
use desktop_lib::detect::state::{MicUseEvent, MicUseState};
use desktop_lib::detect::{MicUser, chip_subject, explain, front_pages, never_rule_for};

// ---- Builders ----------------------------------------------------------------------------------------------------

fn tree(pid: u32, name: &str, render: bool, titles: &[&str]) -> TreeAudio {
    TreeAudio {
        root_pid: pid,
        name: name.into(),
        pfn: None,
        capture_active: true,
        render_active: render,
        titles: titles.iter().map(|t| t.to_string()).collect(),
        urls: Vec::new(),
        test_page: false,
    }
}

fn chrome(render: bool, titles: &[&str]) -> TreeAudio {
    tree(4_200, "chrome.exe", render, titles)
}

fn with_urls(mut t: TreeAudio, urls: &[&str]) -> TreeAudio {
    t.urls = urls.iter().map(|u| u.to_string()).collect();
    t
}

/// The pages in front of the windows as the loop keeps them: a host, or a page's kind.
fn with_pages(t: TreeAudio, urls: &[&str]) -> TreeAudio {
    TreeAudio { urls: front_pages(&strings(urls)), ..t }
}

fn verdict(t: &TreeAudio) -> Verdict {
    decide(t, &[], false, true)
}

/// The person is asked, and nothing starts by itself.
fn is_asked_about(t: &TreeAudio, rules: &[SiteRule]) {
    assert_eq!(decide(t, rules, true, true), Verdict::Ask, "{t:?}");
    assert_eq!(decide(t, rules, false, true), Verdict::Ignore(IgnoreReason::UnknownSite), "nothing by itself: {t:?}");
}

fn rule(id: &str, app: &str, contains: Option<&str>, priority: u8, enabled: bool) -> SiteRule {
    SiteRule {
        id: id.into(),
        app: app.into(),
        host: None,
        title_prefix: None,
        title_contains: contains.map(Into::into),
        title_equals: None,
        priority,
        enabled,
        label: None,
    }
}

fn strings(v: &[&str]) -> Vec<String> {
    v.iter().map(|s| s.to_string()).collect()
}

// ---- Browsers are identified by site (A1.3, A1.4, A1.9) ----------------------------------------------------------

#[test]
fn chatgpt_in_chrome_is_never_recorded() {
    // Dictation into ChatGPT: the built-in never-record rule matches the title, with or without audio playing.
    for render in [false, true] {
        let v = verdict(&chrome(render, &["ChatGPT - Google Chrome"]));
        assert_eq!(v, Verdict::Ignore(IgnoreReason::NeverRecord), "render {render}");
        assert!(!matches!(v, Verdict::Record(_)));
    }
    assert_eq!(verdict(&chrome(false, &["ChatGPT"])), Verdict::Ignore(IgnoreReason::NeverRecord));
}

#[test]
fn a_site_nobody_knows_is_ignored_as_an_unknown_site() {
    assert_eq!(
        verdict(&chrome(true, &["Some article about pottery - Google Chrome"])),
        Verdict::Ignore(IgnoreReason::UnknownSite)
    );
    assert_eq!(verdict(&chrome(true, &[])), Verdict::Ignore(IgnoreReason::UnknownSite), "no titles at all");
}

#[test]
fn a_meet_call_in_chrome_is_recorded_as_google_meet() {
    let t = chrome(true, &["Meet - abc-defg-hij - Google Chrome"]);
    assert_eq!(verdict(&t), Verdict::Record(SourceApp::GoogleMeet));
    assert_eq!(identify(&t, &[]), (Some(SourceApp::GoogleMeet), Some("meet.google.com".into()), false));
}

#[test]
fn whatsapp_web_is_recorded_as_whatsapp_web() {
    assert_eq!(verdict(&chrome(true, &["(3) WhatsApp - Google Chrome"])), Verdict::Record(SourceApp::WhatsappWeb));
    assert_eq!(verdict(&chrome(true, &["WhatsApp"])), Verdict::Record(SourceApp::WhatsappWeb));
}

#[test]
fn a_site_without_audio_playing_is_dictation() {
    assert_eq!(
        verdict(&chrome(false, &["Meet - abc-defg-hij - Google Chrome"])),
        Verdict::Ignore(IgnoreReason::Dictation)
    );
}

#[test]
fn beside_a_built_in_never_record_site_nothing_starts_by_itself_and_a_call_page_is_asked_about() {
    // Two titles and no address: never recorded by itself, but asked about now.
    let t = chrome(true, &["chatgpt.com - Google Chrome", "Meet - x - Google Chrome"]);
    is_asked_about(&t, &[]);
    assert_eq!(identify(&t, &[]), (None, None, false));
    // A Mac: the address of the tab in front of each window, in any order. Also a page with a meeting in it may not be what
    // uses the microphone: that can be a voice chat with the AI site.
    let mac = |ai: &str, page: &str| [[ai, page], [page, ai]].map(|urls| with_pages(tree(77, "com.google.Chrome", true, &[]), &urls));
    for ai in ["https://claude.ai/chat/0b9e", "https://chatgpt.com/c/1", "https://gemini.google.com/app/1"] {
        for page in [
            "https://meet.google.com/abc-defg-hij?authuser=1",
            "https://meet.google.com/",
            "https://meet.google.com/landing",
            "https://meet.google.com/new",
            "https://app.zoom.us/wc/84512345678/join?pwd=x",
            "https://us02web.zoom.us/wc/join/84512345678",
            "https://zoom.us/meeting",
            "https://app.zoom.us/wc/home",
            "https://teams.microsoft.com/v2/",
            "https://web.whatsapp.com/",
            "https://app.slack.com/client/T0/C1",
        ] {
            for t in mac(ai, page) {
                is_asked_about(&t, &[]);
            }
        }
    }
    // Windows: its address bars decide, whatever the titles say (a call may be named after such a site); without them its
    // titles do.
    let meet = "Meet - abc-defg-hij - Google Chrome";
    let asked: [([&str; 2], &[&str]); 14] = [
        (["New chat - Claude - Google Chrome", meet], &["claude.ai/new", "meet.google.com/abc-defg-hij"]),
        (["Trip to Lisbon - Google Chrome", meet], &["chatgpt.com/c/1", "meet.google.com/abc-defg-hij"]),
        (["Claude - Google Chrome", "Meet - ChatGPT training - Google Chrome"], &["claude.ai/new", "meet.google.com/abc-defg-hij"]),
        (["Trip to Lisbon - Google Chrome", "Zoom - Google Chrome"], &["chatgpt.com/c/1", "app.zoom.us/wc/84512345678/join"]),
        (["ChatGPT - Google Chrome", meet], &[]),
        (["New chat - Claude - Google Chrome", meet], &[]),
        (["ChatGPT - Google Chrome", "WhatsApp - Google Chrome"], &[]),
        (["ChatGPT - Google Chrome", "WhatsApp tips - YouTube - Google Chrome"], &[]),
        (["ChatGPT - Google Chrome", "Zoom Meeting - Google Chrome"], &[]),
        (["ChatGPT - Google Chrome", "Meet - Weekly planning - Google Chrome"], &[]),
        (["ChatGPT - Personal - Microsoft Edge", "Meet - abc-defg-hij and 2 more pages - Personal - Microsoft Edge"], &[]),
        (["New chat - Claude - Google Chrome", "WhatsApp - Google Chrome"], &[]),
        (["ChatGPT - Google Chrome", "WhatsApp tips - YouTube - Google Chrome"], &["chatgpt.com", "www.youtube.com/watch?v=1"]),
        (["New chat - Claude - Google Chrome", "WhatsApp - Google Chrome"], &["claude.ai/new", "web.whatsapp.com"]),
    ];
    for (titles, urls) in asked {
        is_asked_about(&with_pages(chrome(true, &titles), urls), &[]);
    }
    // Without sound nobody is asked: it may be dictation.
    let quiet = with_pages(chrome(false, &[]), &["claude.ai/new", "meet.google.com/abc-defg-hij"]);
    assert_eq!(decide(&quiet, &[], true, true), Verdict::Ignore(IgnoreReason::UnknownSite));
}

#[test]
fn a_page_nobody_knows_beside_a_built_in_never_record_site_is_asked_about() {
    let asked = |titles: &[&str], urls: &[&str]| is_asked_about(&with_pages(chrome(true, titles), urls), &[]);
    asked(&[], &["claude.ai", "calls.example.test"]);
    asked(&[], &["calls.example.test", "chatgpt.com", "gemini.google.com"]);
    asked(&["ChatGPT - Google Chrome", "Counter 4 - Google Chrome"], &[]);
    asked(&["New chat - Claude - Google Chrome", "Counter 4 - Google Chrome"], &["claude.ai", "calls.example.test"]);
    // A page without a host counts as any other: a file of this computer, an extension's, one another page filled.
    for page in ["file:///Users/x/Desktop/James.html", "C:/Users/x/Desktop/James.html", "chrome-extension://abcdefghijklmnop/call.html", "about:blank"] {
        asked(&[], &["https://claude.ai/new", page]);
        asked(&[], &[page, "https://claude.ai/new"]);
    }
    // One window's address isn't known. Which of the two is the chat can't be told by their titles, so the name of a
    // meeting starts nothing by itself.
    asked(&["Claude - Google Chrome", "Counter 4 - Google Chrome"], &["claude.ai", UNREAD]);
    asked(&["Trip to Lisbon - Google Chrome", "Zoom Meeting - Google Chrome"], &["chatgpt.com", UNREAD]);
}

#[test]
fn never_record_sites_alone_are_neither_recorded_nor_asked_about() {
    let alone: [(&[&str], &[&str]); 17] = [
        (&[], &["claude.ai"]),
        (&[], &["claude.ai", "chatgpt.com", "gemini.google.com"]),
        (&["ChatGPT - Google Chrome"], &[]),
        (&["New chat - Claude - Google Chrome", "ChatGPT - Google Chrome"], &["claude.ai", "chatgpt.com"]),
        // A chat goes by its own name, also one that sounds like a meeting.
        (&["Trip to Lisbon - Google Chrome"], &["chatgpt.com"]),
        (&["Zoom Meeting notes - Google Chrome"], &["chatgpt.com"]),
        (&["Trip to Lisbon - Google Chrome", "Recipe ideas - Google Chrome"], &["chatgpt.com", "chatgpt.com"]),
        // Every address is known, so no title makes a call of one.
        (&["ChatGPT - Google Chrome", "WhatsApp message help - Google Chrome"], &["chatgpt.com"]),
        (&["Trip to Lisbon - Google Chrome", "Zoom Meeting - Google Chrome"], &["chatgpt.com", "chatgpt.com"]),
        // A new tab is no page, in Arabic and in Urdu either.
        (&["Claude - Google Chrome", "New Tab - Google Chrome"], &["claude.ai"]),
        (&["ChatGPT - Microsoft Edge", "New tab - Personal - Microsoft Edge"], &["chatgpt.com"]),
        (&["ChatGPT - Microsoft Edge", "New tab - Personal - Microsoft Edge"], &[]),
        (&["ChatGPT - Google Chrome", "علامة تبويب جديدة - Google Chrome"], &[]),
        (&["ChatGPT - Google Chrome", "نیا ٹیب - Google Chrome"], &[]),
        (&["ChatGPT \u{2014} Mozilla Firefox", "لسان جديد \u{2014} Mozilla Firefox"], &[]),
        (&["ChatGPT \u{2014} Mozilla Firefox", "Mozilla Firefox"], &[]),
        (&[], &["https://claude.ai/new", "chrome://newtab/"]),
    ];
    for (titles, urls) in alone {
        for sound in [true, false] {
            let t = with_pages(chrome(sound, titles), urls);
            assert_eq!(decide(&t, &[], true, true), Verdict::Ignore(IgnoreReason::NeverRecord), "{titles:?} {urls:?} sound {sound}");
        }
    }
}

#[test]
fn claude_and_gemini_are_never_recorded_by_host_in_the_title_or_the_url() {
    assert_eq!(verdict(&chrome(true, &["claude.ai - Google Chrome"])), Verdict::Ignore(IgnoreReason::NeverRecord));
    let mac = with_urls(tree(77, "com.google.Chrome", true, &[]), &["https://gemini.google.com/app/123"]);
    assert_eq!(verdict(&mac), Verdict::Ignore(IgnoreReason::NeverRecord));
}

#[test]
fn edge_titles_with_a_zero_width_space_in_the_suffix_are_understood() {
    assert_eq!(strip_browser_suffix("Zoom - Microsoft\u{200b} Edge"), "Zoom");
    assert_eq!(strip_browser_suffix("Zoom - Microsoft Edge"), "Zoom");
    assert_eq!(strip_browser_suffix("Zoom \u{2014} Mozilla Firefox"), "Zoom");
    assert_eq!(strip_browser_suffix("Zoom - Brave"), "Zoom");
    assert_eq!(strip_browser_suffix("A page title"), "A page title");
    let edge = tree(10, "msedge.exe", true, &["Meet - abc-defg-hij - Microsoft\u{200b} Edge"]);
    assert_eq!(verdict(&edge), Verdict::Record(SourceApp::GoogleMeet));
}

#[test]
fn zoom_web_matches_the_exact_title_zoom_only() {
    assert_eq!(verdict(&chrome(true, &["Zoom - Google Chrome"])), Verdict::Record(SourceApp::Zoom));
    assert_eq!(verdict(&chrome(true, &["zoom - Microsoft\u{200b} Edge"])), Verdict::Record(SourceApp::Zoom));
    assert_eq!(verdict(&chrome(true, &["Zoom Meeting - Google Chrome"])), Verdict::Record(SourceApp::Zoom));
    assert_eq!(
        verdict(&chrome(true, &["Zoomed-in photos - Google Chrome"])),
        Verdict::Ignore(IgnoreReason::UnknownSite),
        "title_equals is not a substring match"
    );
}

#[test]
fn teams_on_the_web_is_microsoft_teams() {
    assert_eq!(
        verdict(&chrome(true, &["Calendar | Microsoft Teams - Google Chrome"])),
        Verdict::Record(SourceApp::MicrosoftTeams)
    );
    let mac = with_urls(tree(9, "com.apple.Safari", true, &[]), &["https://teams.live.com/v2/"]);
    assert_eq!(verdict(&mac), Verdict::Record(SourceApp::MicrosoftTeams));
}

#[test]
fn a_user_rule_with_a_built_in_id_replaces_it() {
    let disable_whatsapp_web = SiteRule { enabled: false, ..builtin_rules().into_iter().find(|r| r.id == "builtin.whatsapp_web").unwrap() };
    let t = chrome(true, &["WhatsApp - Google Chrome"]);
    assert_eq!(decide(&t, std::slice::from_ref(&disable_whatsapp_web), false, true), Verdict::Ignore(IgnoreReason::UnknownSite));
    // Replacing a never-record built-in lets the user record that site.
    let allow_chatgpt = SiteRule { app: "other".into(), priority: 50, ..builtin_rules().into_iter().find(|r| r.id == "builtin.never_chatgpt").unwrap() };
    assert_eq!(
        decide(&chrome(true, &["ChatGPT - Google Chrome"]), &[allow_chatgpt], false, true),
        Verdict::Record(SourceApp::Other)
    );
}

#[test]
fn a_disabled_rule_is_ignored() {
    let t = chrome(true, &["Daily standup - Google Chrome"]);
    let off = rule("0d7a1d9e-1c2b-4f5e-8a9b-0c1d2e3f4a5b", "zoom", Some("standup"), 40, false);
    assert_eq!(decide(&t, std::slice::from_ref(&off), false, true), Verdict::Ignore(IgnoreReason::UnknownSite));
    let on = SiteRule { enabled: true, ..off };
    assert_eq!(decide(&t, &[on], false, true), Verdict::Record(SourceApp::Zoom));
}

#[test]
fn a_user_never_rule_blocks_a_site() {
    let never = rule("5b0d9a47-2f3c-4f1e-9d6a-7c8b9a0e1f2d", "never", Some("Private notes"), 100, true);
    let never = [never];
    // Alone: never, whatever else is switched on.
    let alone = chrome(true, &["Private notes - Google Chrome"]);
    assert_eq!(decide(&alone, &never, true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
    // The site and the person's rule on one page: the rule.
    let same = with_urls(chrome(true, &["Meet - Private notes - Google Chrome"]), &["meet.google.com"]);
    assert_eq!(decide(&same, &never, true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
    // Beside another page, also a known call: asked, never by itself.
    for beside in ["Meet - abc - Google Chrome", "Counter 4 - Google Chrome"] {
        let t = chrome(true, &["Private notes - Google Chrome", beside]);
        assert_eq!(decide(&t, &never, true, true), Verdict::Ask, "{beside}");
        assert_eq!(decide(&t, &never, false, true), Verdict::Ignore(IgnoreReason::UnknownSite), "{beside}");
    }
    let host = [SiteRule { host: Some("private.example.test".into()), title_contains: None, ..never[0].clone() }];
    let mac = |urls: &[&str]| decide(&with_urls(tree(77, "com.google.Chrome", true, &[]), urls), &host, true, true);
    assert_eq!(mac(&["private.example.test"]), Verdict::Ignore(IgnoreReason::NeverRecord));
    assert_eq!(mac(&["private.example.test", "claude.ai"]), Verdict::Ignore(IgnoreReason::NeverRecord));
    assert_eq!(mac(&["private.example.test", "meet.google.com"]), Verdict::Ask);
    assert_eq!(mac(&["claude.ai", "private.example.test", "meet.google.com"]), Verdict::Ask, "a built-in site beside it changes nothing");
}

#[test]
fn beside_a_built_in_site_the_person_chose_never_for_nothing_starts_by_itself() {
    // Typed in Settings, for a site that is built in too: beside it and beside the others every page is asked about.
    let own = [SiteRule { host: Some("claude.ai".into()), ..rule("5b0d9a47-2f3c-4f1e-9d6a-7c8b9a0e1f2d", "never", None, 100, true) }];
    let mac = |urls: &[&str]| with_pages(tree(77, "com.google.Chrome", true, &[]), urls);
    for never in ["https://claude.ai/new", "https://chatgpt.com/"] {
        for page in ["https://meet.google.com/abc-defg-hij", "https://app.zoom.us/wc/84512345678/join", "https://calls.example.test/room/1"] {
            is_asked_about(&mac(&[never, page]), &own);
        }
    }
    for urls in [&["https://claude.ai/new"][..], &["https://claude.ai/new", "https://chatgpt.com/"]] {
        assert_eq!(decide(&mac(urls), &own, true, true), Verdict::Ignore(IgnoreReason::NeverRecord), "{urls:?}");
    }
}

#[test]
fn rules_with_an_unknown_app_or_empty_patterns_never_match() {
    let typo = rule("7e3f1c2a-0b9d-4e8f-a1b2-c3d4e5f6a7b8", "skype", Some("Daily"), 90, true);
    let empty = rule("8f4a2d3b-1c0e-4f9a-b2c3-d4e5f6a7b8c9", "zoom", Some("   "), 90, true);
    let t = chrome(true, &["Daily - Google Chrome"]);
    assert_eq!(decide(&t, &[typo, empty], false, true), Verdict::Ignore(IgnoreReason::UnknownSite));
}

#[test]
fn the_higher_priority_rule_wins_across_windows() {
    // Meet (30) beats WhatsApp Web (10) whatever the window order.
    for titles in [["WhatsApp - Google Chrome", "Meet - abc - Google Chrome"], ["Meet - abc - Google Chrome", "WhatsApp - Google Chrome"]] {
        assert_eq!(verdict(&chrome(true, &titles)), Verdict::Record(SourceApp::GoogleMeet), "{titles:?}");
    }
    // Ties: user rules first, then table order.
    let tie = rule("9a5b3e4c-2d1f-4a0b-c3d4-e5f6a7b8c9d0", "zoom", Some("Meet"), 30, true);
    assert_eq!(
        match_site(&strings(&["Meet - abc - Google Chrome"]), &[], &[tie]),
        SiteVerdict::App { app: "zoom".into(), rule_id: "9a5b3e4c-2d1f-4a0b-c3d4-e5f6a7b8c9d0".into() }
    );
    assert_eq!(
        match_site(&strings(&["Zoom Meeting", "Microsoft Teams"]), &[], &[]),
        SiteVerdict::App { app: "zoom".into(), rule_id: "builtin.zoom".into() },
        "zoom comes before teams in the table"
    );
}

#[test]
fn tab_urls_match_by_host_or_subdomain_only() {
    let meet = |url: &str| match_site(&[], &strings(&[url]), &[]);
    assert_eq!(meet("https://meet.google.com/abc-defg-hij"), SiteVerdict::App { app: "google_meet".into(), rule_id: "builtin.meet".into() });
    assert_eq!(meet("https://us02web.zoom.us/wc/123/join"), SiteVerdict::App { app: "zoom".into(), rule_id: "builtin.zoom".into() });
    assert_eq!(meet("https://notzoom.us/meeting"), SiteVerdict::Unknown);
    assert_eq!(meet("https://meet.google.com.example.test/abc"), SiteVerdict::Unknown);
    assert_eq!(meet("https://example.test/?next=meet.google.com"), SiteVerdict::Unknown);
}

#[test]
fn url_hosts_are_parsed_without_scheme_user_port_or_path() {
    assert_eq!(url_host("https://user:pw@Meet.Google.com:443/abc?x#y").as_deref(), Some("meet.google.com"));
    assert_eq!(url_host("web.whatsapp.com/").as_deref(), Some("web.whatsapp.com"));
    assert_eq!(url_host("https://chatgpt.com./c/1").as_deref(), Some("chatgpt.com"));
    assert_eq!(url_host("http://[::1]:8080/").as_deref(), Some("::1"));
    assert_eq!(url_host("about:blank").as_deref(), Some("about"));
    assert_eq!(url_host(""), None);
    assert_eq!(url_host("https:///path"), None);
}

#[test]
fn osascript_lists_are_split_into_urls() {
    assert_eq!(
        parse_osascript_list("https://meet.google.com/abc, missing value, https://example.test/a\n"),
        strings(&["https://meet.google.com/abc", "https://example.test/a"])
    );
    assert!(parse_osascript_list("\n").is_empty());
}

// ---- Native apps need two-way audio (A1.1, A1.9) -----------------------------------------------------------------

#[test]
fn a_whatsapp_voice_message_is_not_a_call() {
    assert_eq!(verdict(&tree(300, "WhatsApp.Root.exe", false, &[])), Verdict::Ignore(IgnoreReason::Dictation));
}

#[test]
fn a_whatsapp_call_with_audio_both_ways_is_recorded() {
    assert_eq!(verdict(&tree(300, "WhatsApp.Root.exe", true, &[])), Verdict::Record(SourceApp::Whatsapp));
    let packaged = TreeAudio { pfn: Some("5319275A.WhatsAppDesktop_cv1g1gvanyjgm".into()), ..tree(300, "WhatsApp.exe", true, &[]) };
    assert_eq!(verdict(&packaged), Verdict::Record(SourceApp::Whatsapp));
}

#[test]
fn native_teams_zoom_and_mac_apps_are_recorded_with_two_way_audio() {
    assert_eq!(verdict(&tree(5, "ms-teams.exe", true, &[])), Verdict::Record(SourceApp::MicrosoftTeams));
    assert_eq!(verdict(&tree(5, "Zoom.exe", true, &[])), Verdict::Record(SourceApp::Zoom));
    assert_eq!(verdict(&tree(5, "com.microsoft.teams2", true, &[])), Verdict::Record(SourceApp::MicrosoftTeams));
    assert_eq!(verdict(&tree(5, "net.whatsapp.WhatsAppSMB", true, &[])), Verdict::Record(SourceApp::WhatsappBusiness));
    assert_eq!(verdict(&tree(5, "us.zoom.xos", false, &[])), Verdict::Ignore(IgnoreReason::Dictation));
}

#[test]
fn window_titles_do_not_relabel_a_native_app() {
    // Zoom's own window says "Zoom Meeting"; WhatsApp's says "WhatsApp": identity decides, not titles.
    assert_eq!(verdict(&tree(5, "WhatsApp.exe", true, &["Zoom Meeting"])), Verdict::Record(SourceApp::Whatsapp));
}

#[test]
fn unknown_apps_are_ignored_unless_the_user_asked_to_be_asked() {
    let discord = tree(8, "Discord.exe", true, &[]);
    assert_eq!(decide(&discord, &[], false, true), Verdict::Ignore(IgnoreReason::UnknownApp));
    assert_eq!(decide(&discord, &[], true, true), Verdict::Ask);
    let quiet = tree(8, "Discord.exe", false, &[]);
    assert_eq!(decide(&quiet, &[], true, true), Verdict::Ignore(IgnoreReason::UnknownApp), "no audio: never asked");
    assert_eq!(decide(&chrome(true, &["Some page"]), &[], true, true), Verdict::Ask);
    assert_eq!(decide(&chrome(false, &["Some page"]), &[], true, true), Verdict::Ignore(IgnoreReason::UnknownSite));
}

#[test]
fn an_app_on_the_users_never_list_is_ignored() {
    let never = SiteRule { title_equals: Some("discord.EXE".into()), ..rule("1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d", "never", None, 100, true) };
    assert_eq!(decide(&tree(8, "Discord.exe", true, &[]), std::slice::from_ref(&never), true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
    // `title_equals` of a never rule names apps only; a browser is still judged by its site.
    let chrome_rule = SiteRule { title_equals: Some("chrome.exe".into()), ..never };
    assert_eq!(decide(&chrome(true, &["Meet - x"]), &[chrome_rule], true, true), Verdict::Record(SourceApp::GoogleMeet));
}

#[test]
fn auto_mode_off_ignores_everything() {
    assert_eq!(decide(&tree(5, "Zoom.exe", true, &[]), &[], true, false), Verdict::Ignore(IgnoreReason::AutoOff));
}

#[test]
fn a_whatsapp_package_running_a_browser_image_is_whatsapp_not_a_browser() {
    let t = TreeAudio { pfn: Some("5319275A.WhatsAppDesktop_cv1g1gvanyjgm".into()), ..chrome(true, &["ChatGPT"]) };
    assert_eq!(verdict(&t), Verdict::Record(SourceApp::Whatsapp));
}

// ---- Candidate choice ----------------------------------------------------------------------------------------------

#[test]
fn the_candidate_is_deterministic_native_apps_first_then_lowest_pid() {
    let trees = vec![
        chrome(true, &["Meet - abc"]),                   // pid 4200, browser
        tree(900, "Zoom.exe", true, &[]),               // native
        tree(700, "WhatsApp.exe", true, &[]),           // native, lower pid
        tree(100, "Discord.exe", true, &[]),            // unknown
        tree(50, "chrome.exe", false, &["Meet - abc"]), // dictation
    ];
    let verdicts: Vec<Verdict> = trees.iter().map(verdict).collect();
    assert_eq!(pick_candidate(&trees, &verdicts), Some((700, SourceApp::Whatsapp)));
    let mut reversed = trees.clone();
    reversed.reverse();
    let rv: Vec<Verdict> = reversed.iter().map(verdict).collect();
    assert_eq!(pick_candidate(&reversed, &rv), Some((700, SourceApp::Whatsapp)), "input order does not matter");
    let browsers_only = vec![tree(30, "msedge.exe", true, &["WhatsApp"]), tree(20, "chrome.exe", true, &["Zoom"])];
    let bv: Vec<Verdict> = browsers_only.iter().map(verdict).collect();
    assert_eq!(pick_candidate(&browsers_only, &bv), Some((20, SourceApp::Zoom)));
    assert_eq!(pick_candidate(&[], &[]), None);
}

// ---- The start window and the label decided once (A1.6, A1.9) ------------------------------------------------------

/// Runs the tracker at 1 Hz over `seconds` and returns the events with their times.
fn run(tracker: &mut CallTracker, from_s: u64, seconds: u64, trees: impl Fn(u64) -> Vec<TreeAudio>) -> Vec<(u64, MicUseEvent)> {
    let mut events = Vec::new();
    for s in from_s..from_s + seconds {
        let now = s * 1_000;
        let observed = trees(now);
        let verdicts: Vec<Verdict> = observed.iter().map(verdict).collect();
        if let Some(e) = tracker.tick(now, &observed, &verdicts) {
            events.push((now, e));
        }
    }
    events
}

fn meet(render: bool) -> TreeAudio {
    chrome(render, &["Meet - abc-defg-hij - Google Chrome"])
}

#[test]
fn a_call_starts_after_three_seconds_of_both_signals() {
    let mut tracker = CallTracker::new();
    let events = run(&mut tracker, 0, 6, |_| vec![meet(true)]);
    assert_eq!(events, vec![(3_000, MicUseEvent::Start(SourceApp::GoogleMeet))]);
    assert_eq!(tracker.recorded(), Some((4_200, SourceApp::GoogleMeet)));
}

#[test]
fn audio_dropping_inside_the_start_window_restarts_it() {
    let mut tracker = CallTracker::new();
    // Both signals at 0-1 s, render gone at 2 s, back from 3 s: the window restarts at 3 s and ends at 6 s.
    let events = run(&mut tracker, 0, 10, |now| vec![meet(now != 2_000)]);
    assert_eq!(events, vec![(6_000, MicUseEvent::Start(SourceApp::GoogleMeet))]);
}

#[test]
fn dictation_never_starts_a_recording_however_long_it_lasts() {
    let mut tracker = CallTracker::new();
    assert!(run(&mut tracker, 0, 120, |_| vec![meet(false)]).is_empty());
    assert!(run(&mut tracker, 0, 120, |_| vec![tree(300, "WhatsApp.exe", false, &[])]).is_empty());
    assert_eq!(tracker.state(), MicUseState::Idle);
}

#[test]
fn a_tab_switch_after_the_start_keeps_the_label_and_the_recording() {
    let mut tracker = CallTracker::new();
    let mut events = run(&mut tracker, 0, 5, |_| vec![meet(true)]);
    // The user switches to ChatGPT (never-record) and the call's audio goes quiet for a while.
    events.extend(run(&mut tracker, 5, 30, |now| vec![chrome(now < 20_000, &["ChatGPT - Google Chrome"])]));
    assert_eq!(events, vec![(3_000, MicUseEvent::Start(SourceApp::GoogleMeet))]);
    assert_eq!(tracker.state(), MicUseState::Recording { app: SourceApp::GoogleMeet });
    // The call ends: the microphone is released and the recording stops after the stop window.
    let end = run(&mut tracker, 35, 10, |_| Vec::new());
    assert_eq!(end, vec![(40_000, MicUseEvent::Stop(SourceApp::GoogleMeet))]);
    assert_eq!(tracker.recorded(), None);
    // ChatGPT opened in another window, beside the call.
    let mut tracker = CallTracker::new();
    let mut events = run(&mut tracker, 0, 5, |_| vec![meet(true)]);
    events.extend(run(&mut tracker, 5, 30, |_| vec![chrome(true, &["Meet - abc-defg-hij - Google Chrome", "ChatGPT - Google Chrome"])]));
    assert_eq!(events, vec![(3_000, MicUseEvent::Start(SourceApp::GoogleMeet))]);
    assert_eq!(tracker.recorded(), Some((4_200, SourceApp::GoogleMeet)));
}

#[test]
fn another_tree_with_the_same_app_restarts_the_start_window() {
    let mut tracker = CallTracker::new();
    let events = run(&mut tracker, 0, 8, |now| {
        let pid = if now < 2_000 { 300 } else { 301 };
        vec![tree(pid, "WhatsApp.exe", true, &[])]
    });
    assert_eq!(events, vec![(5_000, MicUseEvent::Start(SourceApp::Whatsapp))]);
    assert_eq!(tracker.recorded(), Some((301, SourceApp::Whatsapp)));
}

#[test]
fn only_the_recorded_tree_keeps_a_recording_alive() {
    let mut tracker = CallTracker::new();
    run(&mut tracker, 0, 4, |_| vec![tree(300, "WhatsApp.exe", true, &[])]);
    // WhatsApp hangs up while Zoom opens: the WhatsApp recording stops; Zoom must earn its own start window.
    let events = run(&mut tracker, 4, 12, |_| vec![tree(900, "Zoom.exe", true, &[])]);
    assert_eq!(
        events,
        vec![(9_000, MicUseEvent::Stop(SourceApp::Whatsapp)), (13_000, MicUseEvent::Start(SourceApp::Zoom))]
    );
}

/// Window test 7, our half: somebody else calls during a call. What Zoom or Teams do with the microphone then is theirs; a
/// recording that runs stays the first call's, with its name, whichever app or tab the second one is in.
#[test]
fn a_second_call_neither_ends_nor_renames_the_recording_of_the_first() {
    let first = || tree(300, "WhatsApp.exe", true, &[]);
    // Another app that would come first for a new recording (the lower number), a second call in the same app, one in the browser.
    let seconds = [tree(100, "Zoom.exe", true, &[]), tree(100, "WhatsApp.exe", true, &[]), meet(true)];
    for second in seconds {
        let mut tracker = CallTracker::new();
        let mut events = run(&mut tracker, 0, 5, |_| vec![first()]);
        // The second call comes, both hold the microphone for 20 s, the first is quiet meanwhile, and the second one ends.
        events.extend(run(&mut tracker, 5, 20, |_| vec![second.clone(), TreeAudio { render_active: false, ..first() }]));
        assert_eq!(tracker.recorded(), Some((300, SourceApp::Whatsapp)), "{}", second.name);
        events.extend(run(&mut tracker, 25, 20, |_| vec![first()]));
        assert_eq!(events, vec![(3_000, MicUseEvent::Start(SourceApp::Whatsapp))], "{}", second.name);
        // The first one ends: that ends the recording, once.
        assert_eq!(run(&mut tracker, 45, 10, |_| Vec::new()), vec![(50_000, MicUseEvent::Stop(SourceApp::Whatsapp))], "{}", second.name);
    }
}

#[test]
fn an_adopted_unknown_tree_is_recorded_as_other_until_it_releases_the_microphone() {
    let mut tracker = CallTracker::new();
    tracker.adopt(100);
    let mut events = run(&mut tracker, 0, 5, |_| vec![tree(100, "Discord.exe", true, &[])]);
    events.extend(run(&mut tracker, 5, 6, |_| Vec::new()));
    assert_eq!(events, vec![(3_000, MicUseEvent::Start(SourceApp::Other)), (10_000, MicUseEvent::Stop(SourceApp::Other))]);
    // Adoption ends with the tree: the next Discord session is unknown again.
    assert!(run(&mut tracker, 20, 10, |_| vec![tree(100, "Discord.exe", true, &[])]).is_empty());
}

// ---- The unknown-app chip (A1.5) -----------------------------------------------------------------------------------

#[test]
fn the_chip_is_offered_after_the_start_window_once_per_ten_minutes() {
    let mut ask = AskTracker::default();
    let trees = vec![tree(100, "Discord.exe", true, &[])];
    let verdicts = vec![Verdict::Ask];
    let mut shown = Vec::new();
    for s in 0..20 {
        if let Some(pid) = ask.tick(s * 1_000, &trees, &verdicts, false) {
            shown.push((s, pid));
        }
    }
    assert_eq!(shown, vec![(3, 100)]);
    assert_eq!(ask.tick(3_000 + ASK_AGAIN_AFTER_MS - 1_000, &trees, &verdicts, false), None);
    assert_eq!(ask.tick(3_000 + ASK_AGAIN_AFTER_MS, &trees, &verdicts, false), Some(100));
}

#[test]
fn the_chip_waits_while_something_records_and_restarts_when_the_ask_stops() {
    let mut ask = AskTracker::default();
    let trees = vec![tree(100, "Discord.exe", true, &[])];
    for s in 0..10 {
        assert_eq!(ask.tick(s * 1_000, &trees, &[Verdict::Ask], true), None, "recording");
    }
    assert_eq!(ask.tick(10_000, &trees, &[Verdict::Ask], false), Some(100));
    let mut fresh = AskTracker::default();
    fresh.tick(0, &trees, &[Verdict::Ask], false);
    fresh.tick(1_000, &trees, &[Verdict::Ignore(IgnoreReason::UnknownApp)], false);
    assert_eq!(fresh.tick(3_000, &trees, &[Verdict::Ask], false), None, "the window restarted at 3 s");
    assert_eq!(fresh.tick(6_000, &trees, &[Verdict::Ask], false), Some(100));
}

#[test]
fn ignore_silences_a_tree_until_it_releases_the_microphone() {
    let mut ask = AskTracker::default();
    let trees = vec![tree(100, "Discord.exe", true, &[])];
    ask.suppress(100);
    for s in 0..30 {
        assert_eq!(ask.tick(s * 1_000, &trees, &[Verdict::Ask], false), None);
    }
    assert!(ask.is_suppressed(100));
    ask.tick(30_000, &[], &[], false); // released
    assert!(!ask.is_suppressed(100));
    for s in 31..34 {
        ask.tick(s * 1_000, &trees, &[Verdict::Ask], false);
    }
    assert_eq!(ask.tick(34_000, &trees, &[Verdict::Ask], false), Some(100));
}

#[test]
fn always_ignore_builds_a_never_rule_for_the_site_s_host_or_the_app() {
    let id = || "2b3c4d5e-6f7a-4b8c-9d0e-1f2a3b4c5d6e".to_string();
    let rule = |t: &TreeAudio| never_rule_for(id(), &t.name, &chip_subject(t, None, &desktop_lib::detect::web_calls::CallSites::fallback()));
    let notes = with_urls(chrome(true, &[]), &["notes.example.test"]);
    let host = rule(&notes).unwrap();
    assert_eq!((host.app.as_str(), host.host.as_deref(), host.title_contains.as_deref(), host.priority, host.enabled), ("never", Some("notes.example.test"), None, 100, true));
    // A calling site on Windows, known by its title: kept by its domain, with its name for Settings.
    let huddle = chrome(true, &["Standup - Acme - Slack - Google Chrome"]);
    let product = rule(&huddle).unwrap();
    assert_eq!((product.host.as_deref(), product.title_contains.as_deref(), product.label.as_deref()), (Some("slack.com"), None, Some("Slack")));
    let app = rule(&tree(8, "Discord.exe", true, &["ignored for apps"])).unwrap();
    assert_eq!((app.title_equals.as_deref(), app.title_contains.as_deref(), app.label.as_deref()), (Some("Discord.exe"), None, Some("Discord")));
    // Never a page's title: a tab whose site can't be told keeps nothing (never the whole browser).
    assert_eq!(rule(&chrome(true, &["Voice memo studio - Google Chrome"])), None, "a title is not a site");
    assert_eq!(rule(&chrome(true, &["  "])), None, "nothing specific to match");
    assert_eq!(rule(&tree(9, "a protected process", true, &[])), None, "would match every protected process");
    // The rule it builds really silences that tree.
    assert_eq!(decide(&tree(8, "Discord.exe", true, &[]), &[app], true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
    assert_eq!(decide(&notes, std::slice::from_ref(&host), true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
    assert_eq!(decide(&huddle, &[product], true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
    // Only that site.
    assert_eq!(decide(&with_urls(chrome(true, &[]), &["other.example.test"]), &[host], true, true), Verdict::Ask);
}

// ---- The Record screen explainer (A1.8) ----------------------------------------------------------------------------

fn explained(t: &TreeAudio, recording: Option<(u32, SourceApp)>) -> MicUser {
    explain(t, &verdict(t), &[], recording)
}

#[test]
fn the_explainer_says_why_for_each_tree() {
    let meet_user = explained(&meet(true), None);
    assert_eq!((meet_user.app.as_deref(), meet_user.site.as_deref(), meet_user.decision.as_str(), meet_user.reason.as_deref()), (Some("google_meet"), Some("meet.google.com"), "auto_record", None));
    assert!(meet_user.holds_mic && meet_user.plays_audio);

    let dictation = explained(&tree(300, "WhatsApp.exe", false, &[]), None);
    assert_eq!((dictation.app.as_deref(), dictation.decision.as_str(), dictation.reason.as_deref()), (Some("whatsapp"), "ignored", Some("dictation")));
    assert!(!dictation.plays_audio);

    let unknown = explained(&chrome(false, &["Some page"]), None);
    assert_eq!((unknown.app, unknown.site, unknown.decision.as_str(), unknown.reason.as_deref()), (None, None, "ignored", Some("unknown_site")));

    let never = explained(&chrome(true, &["ChatGPT"]), None);
    assert_eq!((never.site.as_deref(), never.reason.as_deref()), (Some("chatgpt.com"), Some("never_record")));

    let off = explain(&meet(true), &decide(&meet(true), &[], false, false), &[], None);
    assert_eq!((off.decision.as_str(), off.reason.as_deref()), ("off", Some("auto_off")));

    let asked = explain(&tree(8, "Discord.exe", true, &[]), &Verdict::Ask, &[], None);
    assert_eq!((asked.decision.as_str(), asked.reason), ("ask", None));
}

#[test]
fn the_explainer_stays_true_beside_a_never_record_site() {
    let line = |t: &TreeAudio, v: &Verdict, rules: &[SiteRule]| {
        let user = explain(t, v, rules, None);
        (user.app, user.site, user.decision, user.reason)
    };
    let said = |app: Option<&str>, site: Option<&str>, decision: &str, reason: Option<&str>| (app.map(String::from), site.map(String::from), decision.to_string(), reason.map(String::from));
    let unknown = Verdict::Ignore(IgnoreReason::UnknownSite);
    // A built-in one beside a call page or a page nobody knows: asked, and after Not now that page is the reason.
    let meet = with_pages(chrome(true, &[]), &["claude.ai/new", "meet.google.com/abc-defg-hij"]);
    assert_eq!(line(&meet, &Verdict::Ask, &[]), said(None, None, "ask", None));
    let page = with_pages(chrome(true, &[]), &["claude.ai/new", "calls.example.test"]);
    assert_eq!(line(&page, &Verdict::Ask, &[]), said(None, None, "ask", None));
    assert_eq!(line(&page, &unknown, &[]), said(None, None, "ignored", Some("unknown_site")));
    // The never-record list is the reason only when nothing else is in front.
    let alone = with_pages(chrome(true, &[]), &["claude.ai/new", "chrome://newtab/"]);
    assert_eq!(line(&alone, &verdict(&alone), &[]), said(None, Some("claude.ai"), "ignored", Some("never_record")));
    let quiet = TreeAudio { render_active: false, ..page };
    assert_eq!(line(&quiet, &verdict(&quiet), &[]), said(None, None, "ignored", Some("unknown_site")));
    let own = [SiteRule { host: Some("private.example.test".into()), ..rule("5b0d9a47-2f3c-4f1e-9d6a-7c8b9a0e1f2d", "never", None, 100, true) }];
    let both = with_pages(chrome(true, &[]), &["private.example.test", "meet.google.com/abc-defg-hij"]);
    assert_eq!(line(&both, &unknown, &own), said(None, None, "ignored", Some("unknown_site")));
    // A call app that is switched off is told as that.
    let off = Verdict::Ignore(IgnoreReason::AppOff);
    assert_eq!(line(&both, &off, &own), said(Some("google_meet"), Some("meet.google.com"), "ignored", Some("app_off")));
    let whatsapp = with_pages(chrome(true, &[]), &["claude.ai/new", "web.whatsapp.com"]);
    assert_eq!(line(&whatsapp, &off, &[]), said(Some("whatsapp_web"), Some("web.whatsapp.com"), "ignored", Some("app_off")));
    assert_eq!(line(&meet, &off, &[]), said(Some("google_meet"), Some("meet.google.com"), "ignored", Some("app_off")));
}

#[test]
fn the_recorded_tree_keeps_its_label_in_the_explainer_after_a_tab_switch() {
    let switched = chrome(true, &["ChatGPT - Google Chrome"]);
    let user = explained(&switched, Some((4_200, SourceApp::GoogleMeet)));
    assert_eq!((user.app.as_deref(), user.decision.as_str(), user.reason), (Some("google_meet"), "recording", None));
    let other_tree = explained(&tree(5, "Zoom.exe", true, &[]), Some((4_200, SourceApp::GoogleMeet)));
    assert_eq!(other_tree.decision, "auto_record");
}

// ---- Process tree roots (Windows) --------------------------------------------------------------------------------

#[cfg(windows)]
mod roots {
    use std::collections::HashMap;

    use desktop_lib::audio::platform::windows::resolve_root_with;

    type Row = (u32, &'static str, Option<&'static str>);

    fn identities(rows: &[Row]) -> impl Fn(u32) -> (String, Option<String>) + use<> {
        let table: HashMap<u32, (String, Option<String>)> =
            rows.iter().map(|(pid, image, pfn)| (*pid, (image.to_string(), pfn.map(str::to_string)))).collect();
        move |pid| table.get(&pid).cloned().unwrap_or_default()
    }

    fn parents(chain: &[u32]) -> HashMap<u32, u32> {
        let mut map: HashMap<u32, u32> = chain.windows(2).map(|w| (w[0], w[1])).collect();
        map.insert(*chain.last().unwrap(), 0);
        map
    }

    #[test]
    fn a_chrome_utility_process_belongs_to_the_chrome_browser_process() {
        // chrome (audio service) <- chrome (browser) <- explorer
        let who = identities(&[(30, "chrome.exe", None), (20, "chrome.exe", None), (10, "explorer.exe", None)]);
        assert_eq!(resolve_root_with(30, &parents(&[30, 20, 10]), &who), 20);
        assert_eq!(resolve_root_with(20, &parents(&[30, 20, 10]), &who), 20, "the browser process is its own root");
    }

    #[test]
    fn a_webview2_helper_belongs_to_whatsapp() {
        let who = identities(&[
            (600, "msedgewebview2.exe", None),
            (500, "msedgewebview2.exe", None),
            (300, "WhatsApp.Root.exe", Some("5319275A.51895FA4EA97F_cv1g1gvanyjgm")),
            (200, "explorer.exe", None),
        ]);
        assert_eq!(resolve_root_with(600, &parents(&[600, 500, 300, 200]), &who), 300);
    }

    #[test]
    fn a_teams_webview_belongs_to_teams_and_zoom_helpers_to_zoom() {
        let teams = identities(&[(30, "msedgewebview2.exe", None), (20, "ms-teams.exe", Some("MSTeams_8wekyb3d8bbwe")), (10, "explorer.exe", None)]);
        assert_eq!(resolve_root_with(30, &parents(&[30, 20, 10]), &teams), 20);
        let zoom = identities(&[(30, "CptHost.exe", None), (20, "Zoom.exe", None), (10, "explorer.exe", None)]);
        assert_eq!(resolve_root_with(30, &parents(&[30, 20, 10]), &zoom), 20);
    }

    #[test]
    fn an_unknown_multi_process_app_is_rooted_at_its_top_same_name_ancestor() {
        let who = identities(&[(40, "Discord.exe", None), (30, "Discord.exe", None), (20, "Discord.exe", None), (10, "explorer.exe", None)]);
        assert_eq!(resolve_root_with(40, &parents(&[40, 30, 20, 10]), &who), 20);
        let single = identities(&[(40, "obs64.exe", None), (10, "explorer.exe", None)]);
        assert_eq!(resolve_root_with(40, &parents(&[40, 10]), &single), 40);
        assert_eq!(resolve_root_with(40, &HashMap::new(), &single), 40, "no parent table");
    }

    #[test]
    fn a_zoom_launched_from_chrome_is_its_own_tree() {
        let who = identities(&[(30, "Zoom.exe", None), (20, "chrome.exe", None), (10, "explorer.exe", None)]);
        assert_eq!(resolve_root_with(30, &parents(&[30, 20, 10]), &who), 30);
    }

    #[test]
    fn an_unreadable_process_stays_its_own_root() {
        let who = identities(&[(10, "explorer.exe", None)]);
        assert_eq!(resolve_root_with(40, &parents(&[40, 30, 10]), &who), 40);
    }

    #[test]
    fn cycles_and_self_parents_terminate() {
        let who = identities(&[(1, "app.exe", None), (2, "app.exe", None), (3, "app.exe", None)]);
        let r = resolve_root_with(1, &HashMap::from([(1, 2), (2, 3), (3, 1)]), &who);
        assert!([1, 2, 3].contains(&r));
        assert_eq!(resolve_root_with(5, &HashMap::from([(5, 5)]), identities(&[(5, "app.exe", None)])), 5);
        let browsers = identities(&[(1, "chrome.exe", None), (2, "chrome.exe", None)]);
        let r = resolve_root_with(1, &HashMap::from([(1, 2), (2, 1)]), &browsers);
        assert!([1, 2].contains(&r));
    }

    #[test]
    fn a_very_deep_same_name_chain_is_cheap() {
        let chain: Vec<u32> = (1..=20_000).rev().collect();
        let rows: Vec<(u32, String, Option<String>)> = chain.iter().map(|p| (*p, "app.exe".to_string(), None)).collect();
        let who = move |pid: u32| rows.iter().find(|r| r.0 == pid).map(|r| (r.1.clone(), r.2.clone())).unwrap_or_default();
        let started = std::time::Instant::now();
        let root = resolve_root_with(20_000, &parents(&chain), who);
        assert!(root >= 20_000 - 8, "the walk is bounded: {root}");
        assert!(started.elapsed() < std::time::Duration::from_secs(5));
    }
}

// ---- The meeting screen moments look at (v1.5) -------------------------------------------------------------------

#[test]
fn screen_moments_look_at_the_call_app_on_the_microphone_also_with_auto_mode_off() {
    use desktop_lib::detect::meeting_tree;
    let zoom = tree(900, "Zoom.exe", true, &["Zoom Meeting"]);
    let meet = chrome(true, &["Meet - abc-defg-hij - Google Chrome"]);
    let dictation = tree(700, "WINWORD.EXE", false, &[]);

    let found = meeting_tree(&[dictation.clone(), meet.clone(), zoom.clone()], &[], None).expect("a call app holds the mic");
    assert_eq!((found.root_pid, found.app, found.name.as_str(), found.browser), (900, SourceApp::Zoom, "Zoom.exe", false), "native apps first");

    let browser = meeting_tree(&[meet], &[], None).unwrap();
    assert_eq!((browser.app, browser.browser), (SourceApp::GoogleMeet, true));

    assert_eq!(meeting_tree(&[dictation], &[], None), None, "holding the microphone alone is no meeting");
}

#[test]
fn the_recorded_tree_stays_the_meeting_while_it_records() {
    use desktop_lib::detect::meeting_tree;
    let whatsapp = tree(300, "WhatsApp.exe", true, &["WhatsApp"]);
    let zoom = tree(900, "Zoom.exe", true, &["Zoom Meeting"]);
    // Auto mode records WhatsApp, labelled at start; Zoom joining later does not take the screens over.
    let found = meeting_tree(&[whatsapp, zoom], &[], Some((300, SourceApp::Whatsapp))).unwrap();
    assert_eq!((found.root_pid, found.app), (300, SourceApp::Whatsapp));
    // The recorded tree is gone: no meeting window for now.
    assert_eq!(meeting_tree(&[tree(900, "Zoom.exe", true, &[])], &[], Some((300, SourceApp::Whatsapp))), None);
}

// ---- Call rules (contract 2.0.0-w) ----------------------------------------------------------------------------------

#[test]
fn a_source_or_default_dont_record_never_starts_capture_and_says_why() {
    let source = |app: &str, action: &str| CallRule { id: app.into(), kind: "source".into(), source_app: Some(app.into()), action: action.into(), ..CallRule::default() };
    let rules = Policy::account(CallRules { after_call: Some("always_audio".into()), rules: vec![source("zoom", "dont_record"), source("google_meet", "ask")], ..CallRules::default() });
    assert_eq!(apply_call_rules(Verdict::Record(SourceApp::Zoom), &rules), Verdict::Ignore(IgnoreReason::CallRule));
    assert_eq!(apply_call_rules(Verdict::Record(SourceApp::GoogleMeet), &rules), Verdict::Record(SourceApp::GoogleMeet), "ask: the default records");
    assert_eq!(IgnoreReason::CallRule.as_str(), "call_rule");
    // The default's Don't record: no call starts by itself, but a Source rule that records still does.
    let quiet = Policy::account(CallRules { after_call: Some("dont_record".into()), rules: vec![source("zoom", "always_transcribe")], ..CallRules::default() });
    assert_eq!(apply_call_rules(Verdict::Record(SourceApp::MicrosoftTeams), &quiet), Verdict::Ignore(IgnoreReason::CallRule));
    assert_eq!(apply_call_rules(Verdict::Record(SourceApp::Zoom), &quiet), Verdict::Record(SourceApp::Zoom));
    // The flag off (no account rules): nothing changes.
    assert_eq!(apply_call_rules(Verdict::Record(SourceApp::Zoom), &Policy::default()), Verdict::Record(SourceApp::Zoom));
    assert_eq!(apply_call_rules(Verdict::Ask, &rules), Verdict::Ask);
}

// ---- Whether the call plays sound ("Can't hear your computer's sound") ------------------------------------------

#[test]
fn the_call_plays_sound_when_the_recorded_app_or_a_two_way_app_runs_its_output() {
    use desktop_lib::detect::decide::call_plays;
    let whatsapp = tree(400, "net.whatsapp.WhatsApp", true, &[]);
    let quiet_zoom = tree(500, "us.zoom.xos", false, &[]);
    // The recorded call's own app decides.
    assert!(call_plays(&[whatsapp.clone(), quiet_zoom.clone()], Some(400)));
    assert!(!call_plays(&[whatsapp.clone(), quiet_zoom.clone()], Some(500)), "another app playing is not the call");
    // A call recorded by hand (no app known): any app that holds the microphone and runs its sound output.
    assert!(call_plays(std::slice::from_ref(&whatsapp), None));
    assert!(!call_plays(std::slice::from_ref(&quiet_zoom), None));
    // The recorded app gone from the list: nothing known to play.
    assert!(!call_plays(&[quiet_zoom], Some(400)));
    assert!(!call_plays(&[], None));
}
