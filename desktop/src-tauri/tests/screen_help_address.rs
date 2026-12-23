//! Screen help's test-page check by the tab's address on Windows (PARITY 42, the Mac's tab check): which addresses are
//! a test site, which windows may have their address bar read (never a private one), and that the address stays on
//! the reader's worker (only its yes or no leaves it).

use desktop_lib::assist::screen_help::{ASSESSMENT_SITES, address_may_be_read, address_on_test_site};

#[test]
fn a_test_site_is_known_by_its_host_with_or_without_the_scheme() {
    for address in [
        "https://www.hackerrank.com/tests/abc123",
        "hackerrank.com/tests/abc123",
        "HackerRank.com",
        "app.codility.com/test/xyz",
        "https://coderpad.io/ABCD",
        "https://user@app.codesignal.com:443/test",
        "https://leetcode.com/assessment/42",
        "examity.com.",
        "https://proctoru.com?id=1",
        "hackerrank.com/tests?next=https://example.org",
        "www.hackerrank.com/tests/abc#https://example.org",
        "view-source:https://www.hackerrank.com/tests/abc",
    ] {
        assert!(address_on_test_site(address), "{address}");
    }
    // Every site on the list, at its own host (and its path when it has one).
    for site in ASSESSMENT_SITES {
        assert!(address_on_test_site(&format!("https://{site}/x")) || address_on_test_site(&format!("https://{site}")), "{site}");
    }
}

#[test]
fn other_addresses_and_search_words_are_no_test_site() {
    for address in [
        "",
        "   ",
        "https://leetcode.com/problems/two-sum",
        "leetcode.com",
        "https://notcodility.com/test",
        "https://hackerrank.com.example.org/tests",
        "https://example.org/?next=hackerrank.com",
        "https://example.org/hackerrank.com",
        "hackerrank tips for interviews",
        "how to pass codility.com tests",
        "https://www.google.com/search?q=hackerrank.com",
        "file:///C:/notes/hackerrank.com.txt",
        "example.org/?u=https://hackerrank.com",
        "example.org/go/https://hackerrank.com/tests",
        "not a scheme://hackerrank.com",
    ] {
        assert!(!address_on_test_site(address), "{address}");
    }
}

#[test]
fn only_a_browser_window_that_is_not_private_has_its_bar_read() {
    // Chromium: its accessible name must be known and not private (Chrome and Brave say so there only).
    assert!(address_may_be_read("chrome.exe", "Task 1 - Google Chrome", Some("Task 1 - Google Chrome")));
    assert!(address_may_be_read("msedge.exe", "Task 1 - Personal - Microsoft Edge", Some("Task 1 - Personal - Microsoft Edge")));
    assert!(!address_may_be_read("chrome.exe", "Task 1 - Google Chrome", Some("Task 1 - Google Chrome (Incognito)")));
    assert!(!address_may_be_read("brave.exe", "Task 1 - Brave", Some("Task 1 - Brave (Private)")));
    assert!(!address_may_be_read("chrome.exe", "Task 1 - Google Chrome", None), "a name not read counts as private");
    assert!(!address_may_be_read("msedge.exe", "Task 1 - [InPrivate] - Microsoft Edge", Some("Task 1 - [InPrivate] - Microsoft Edge")));
    // Firefox says it in its title.
    assert!(address_may_be_read("firefox.exe", "Task 1 \u{2014} Mozilla Firefox", None));
    assert!(!address_may_be_read("firefox.exe", "Task 1 \u{2014} Mozilla Firefox Private Browsing", None));
    // Not a browser: never read.
    assert!(!address_may_be_read("Code.exe", "main.rs - Visual Studio Code", Some("main.rs - Visual Studio Code")));
    assert!(!address_may_be_read("", "", None));
}

/// The Windows reader keeps the address on its worker: its body reads one window, decides yes or no there, and logs,
/// keeps and sends nothing.
#[test]
fn the_windows_reader_reads_one_window_and_lets_only_its_answer_out() {
    let source = std::fs::read_to_string(concat!(env!("CARGO_MANIFEST_DIR"), "/src/audio/platform/windows.rs")).unwrap();
    let start = source.find("pub fn window_on_test_site(").expect("the reader");
    let end = start + source[start..].find("\n/// Walks up to 8 parents").expect("its end");
    let reader = &source[start..end];
    for never in ["log::", "println!", "eprintln!", "tracing::", ".emit(", "settings", "write(", "CaptureLog", "diagnostic"] {
        assert!(!reader.contains(never), "the reader must not use {never}");
    }
    assert_eq!(reader.matches("ElementFromHandle(").count(), 1, "one window, the picked one");
    assert!(reader.contains("address_may_be_read(image, title, name.as_deref())"), "private or not, before any bar is read");
    assert!(reader.contains("-> bool"), "only a yes or no comes back");
    assert!(reader.contains("recv_timeout(ADDRESS_BAR_DEADLINE)"));
    let call = source[start..].find("ElementFromHandle(HWND(hwnd").unwrap() + start;
    let private_check = source[start..].find("address_may_be_read(image").unwrap() + start;
    let bar = source[start..].find("FindFirst(TreeScope_Descendants, &toolbar)").unwrap() + start;
    assert!(call < private_check && private_check < bar);
}
