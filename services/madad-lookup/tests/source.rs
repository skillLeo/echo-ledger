//! Rules the source itself keeps: one address, no log, and a table that is complete.

use std::fs;

use serde_json::Value as J;

fn source() -> Vec<(String, String)> {
    let folder = concat!(env!("CARGO_MANIFEST_DIR"), "/src");
    let files: Vec<(String, String)> = fs::read_dir(folder)
        .unwrap()
        .map(|f| f.unwrap().path())
        .map(|p| (p.file_name().unwrap().to_string_lossy().into_owned(), fs::read_to_string(&p).unwrap()))
        .collect();
    assert!(files.len() >= 8, "{} files", files.len());
    files
}

/// The lines without their comments.
fn code(text: &str) -> String {
    text.lines().filter(|l| !l.trim_start().starts_with("//")).collect::<Vec<_>>().join("\n")
}

#[test]
fn there_is_one_address() {
    let mut addresses = Vec::new();
    for (file, text) in source() {
        for part in code(&text).split("https://").skip(1) {
            let address: String = part.chars().take_while(|c| !c.is_whitespace() && *c != '"').collect();
            // "https://" itself is compared with and written in front of a page's own name.
            if !address.is_empty() && !address.starts_with('{') {
                addresses.push(format!("{file}: https://{address}"));
            }
        }
        assert!(!code(&text).contains("http://"), "{file}");
    }
    assert_eq!(addresses, ["company.rs: https://api.anthropic.com/v1/messages"]);
}

#[test]
fn it_writes_to_no_log_and_no_screen() {
    for (file, text) in source() {
        for word in ["println!", "eprintln!", "print!", "dbg!", "tracing", "log::", "std::fs", "std::env", "std::process"] {
            assert!(!code(&text).contains(word), "{file} has {word}");
        }
    }
}

#[test]
fn the_table_is_complete() {
    let table: J = serde_json::from_str(include_str!("../data/public.json")).unwrap();
    assert_eq!(table["needs_native_check"], true, "the Arabic and Urdu words wait for a native reader");
    let list = |key: &str| table[key].as_array().unwrap().clone();
    let text = |v: &J| v.as_str().unwrap().to_owned();
    assert_eq!(list("subjects").len(), 15);
    let mut codes: Vec<String> = list("countries").iter().map(|c| text(&c["code"])).collect();
    codes.sort();
    assert_eq!(codes, ["AE", "BH", "GB", "KW", "OM", "PK", "QA", "SA", "US"]);
    for subject in list("subjects") {
        let ask = text(&subject["ask"]);
        let open: Vec<&str> = ask.split('{').skip(1).map(|p| p.split('}').next().unwrap()).collect();
        assert!(ask.is_ascii() && open.iter().all(|p| ["country", "year", "day", "office", "from", "to", "day_today"].contains(p)), "{ask}");
        assert!(subject["id"] == "exchange_rate" || open.contains(&"country"), "{ask}");
        for lang in ["en", "ar", "ur"] {
            assert!(!text(&subject["names"][lang]).is_empty());
        }
    }
    // "Open until 5": a word that is fine in opening hours stops nothing there only when it stands in one of the two lists.
    let quote = |key: &str| table["quote"][key].as_array().unwrap().clone();
    assert!(quote("another_case_not_for_time").iter().all(|word| !quote("another_case").contains(word)));
    for country in list("countries") {
        let sites = country["sites"].as_array().unwrap();
        assert!(!sites.is_empty() && sites.len() <= 20, "{}", country["code"]);
        for site in sites {
            let host = text(&site["host"]);
            assert!(host.contains('.') && host.bytes().all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'.' || b == b'-'), "{host}");
            assert_eq!(text(&site["read"]).len(), 10, "{host}: the day it was opened and read");
        }
    }
}
