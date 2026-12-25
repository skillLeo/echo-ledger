//! Runs data/names.json against the names of a call.

use std::collections::HashMap;

use madad_core::names::{NameIn, NameList, Written};
use serde_json::{Value as J, json};

fn data() -> J {
    serde_json::from_str(include_str!("../data/names.json")).expect("data/names.json is valid JSON")
}

fn s<'a>(case: &'a J, key: &str) -> &'a str {
    case[key].as_str().unwrap_or_else(|| panic!("{key} is a string in {case}"))
}

fn strings<'a>(case: &'a J, key: &str) -> Vec<&'a str> {
    let list = case[key].as_array().unwrap_or_else(|| panic!("{key} is a list in {case}"));
    list.iter().map(|x| x.as_str().expect("a string")).collect()
}

fn names(d: &J) -> NameList {
    let list: Vec<NameIn> = d["names"]
        .as_array()
        .expect("names")
        .iter()
        .map(|n| NameIn {
            id: s(n, "id").to_string(),
            kind: n.get("kind").and_then(J::as_str).map(str::to_string),
            forms: strings(n, "forms").into_iter().map(str::to_string).collect(),
        })
        .collect();
    NameList::new(&list)
}

/// A list of names with one form each; every name is its own id.
fn list_of(kind: &str, forms: &[&str]) -> NameList {
    let name = |f: &&str| NameIn { id: f.to_string(), kind: Some(kind.to_string()), forms: vec![f.to_string()] };
    NameList::new(&forms.iter().map(name).collect::<Vec<_>>())
}

/// The names of a case that brings its own list, people if it says no other `kind`: "Hassan", or ["Salim", "سالم"] for one with
/// several forms. The first form is the id.
fn own_list(case: &J) -> NameList {
    let people = case["list"].as_array().expect("list").iter().map(|n| {
        let forms: Vec<String> = match n {
            J::String(form) => vec![form.clone()],
            _ => n.as_array().expect("forms").iter().map(|f| f.as_str().expect("a form").to_string()).collect(),
        };
        NameIn { id: forms[0].clone(), kind: Some(case["kind"].as_str().unwrap_or("person").to_string()), forms }
    });
    NameList::new(&people.collect::<Vec<_>>())
}

fn arabic(name: &str) -> bool {
    madad_core::text::arabic_letters(name)
}

/// Runs every case of one section; fails once with all the differences.
fn run(section: &str, wrong: impl Fn(&NameList, &J) -> Vec<String>) {
    let d = data();
    let list = names(&d);
    let cases = d[section].as_array().expect("section");
    let (mut lines, mut failed) = (Vec::new(), 0);
    for c in cases {
        let w = wrong(&list, c);
        failed += usize::from(!w.is_empty());
        lines.extend(w.into_iter().map(|x| format!("{}: {x}", s(c, "id"))));
    }
    println!("{section}: {} of {} pass", cases.len() - failed, cases.len());
    assert!(!cases.is_empty(), "no {section} cases");
    assert!(lines.is_empty(), "{section}: {failed} of {} fail:\n{}", cases.len(), lines.join("\n"));
}

/// One answer of a case against what the table wants.
fn check(got: J, want: &J) -> Vec<String> {
    if got == *want { Vec::new() } else { vec![format!("got {got}, want {want}")] }
}

/// The words of both sides of every doubt.
fn doubts(list: &NameList, ear1: &str, ear2: &str, lang: &str) -> J {
    let text = |f: &Option<madad_core::key_facts::Fact>| f.as_ref().map_or(J::Null, |f| J::String(f.text.clone()));
    J::Array(list.compare(ear1, ear2, lang).iter().map(|d| json!([text(&d.first), text(&d.second)])).collect())
}

#[test]
fn find() {
    run("find", |list, c| {
        let found = list.find(s(c, "text"), s(c, "lang"));
        check(J::Array(found.iter().map(|f| json!([f.text, f.ids[0], f.how])).collect()), &c["want"])
    });
}

#[test]
fn write() {
    run("write", |list, c| check(J::String(list.write(s(c, "text"), s(c, "lang"))), &c["want"]));
}

#[test]
fn compare() {
    run("compare", |list, c| check(doubts(list, s(c, "ear1"), s(c, "ear2"), s(c, "lang")), &c["doubts"]));
}

/// A sentence with a name, for two names that are compared: its language, and the sentence with each of them.
fn sentences(one: &str, two: &str) -> (&'static str, String, String) {
    if arabic(one) && arabic(two) {
        ("ar", format!("سألت {one} اليوم"), format!("سألت {two} اليوم"))
    } else {
        ("en", format!("I will ask {one} today"), format!("I will ask {two} today"))
    }
}

/// One name of the list, another name heard in the same sentence: what is found, written and doubted.
fn heard(kind: &str, listed: &str, heard: &str, same: bool) -> Vec<String> {
    let (lang, line, other) = sentences(heard, listed);
    let list = list_of(kind, &[listed]);
    let mut wrong = Vec::new();
    let mut must = |ok: bool, what: String| {
        if !ok {
            wrong.push(format!("list {listed}, heard {heard}: {what}"));
        }
    };
    let found: Vec<(String, &str)> = list.find(&line, lang).into_iter().map(|f| (f.text, f.how)).collect();
    if same {
        must(found == [(heard.to_string(), "same")], format!("found {found:?}"));
    } else {
        must(!found.contains(&(heard.to_string(), "same")), "taken for the name of the list".to_string());
    }
    // a name is written like the list only in its own letters, and in Arabic only when they are other ones or miss a hamza
    let hamzas = |name: &str| name.chars().filter(|c| "أإآؤئء".contains(*c)).count();
    let other_letters = || madad_core::text::fold(listed, "ar") != madad_core::text::fold(heard, "ar") || hamzas(listed) > hamzas(heard);
    let own_letters = arabic(listed) == arabic(heard) && (!arabic(listed) || other_letters());
    let want = if same && own_letters { &other } else { &line };
    let written = list.write(&line, lang);
    must(written == *want, format!("written {written:?}"));
    let count = |a: &str, b: &str| list.compare(a, b, lang).len();
    let one = usize::from(!same);
    must(count(&line, &other) == one && count(&other, &line) == one, format!("{} doubts, want {one}", count(&line, &other)));
    must(count(&line, &line) == 0, "a doubt although both heard the same".to_string());
    wrong
}

#[test]
fn spellings() {
    run("spellings", |_, c| {
        let (kind, same, other) = (s(c, "kind"), strings(c, "same"), strings(c, "other"));
        let mut wrong = Vec::new();
        for a in &same {
            for b in same.iter().filter(|b| *b != a) {
                wrong.extend(heard(kind, a, b, true));
            }
            for b in &other {
                wrong.extend(heard(kind, a, b, false));
                wrong.extend(heard(kind, b, a, false));
            }
        }
        wrong
    });
}

/// A case with its own list: what is found and written.
fn found_and_written(c: &J) -> Vec<String> {
    let (list, text, lang) = (own_list(c), s(c, "text"), s(c, "lang"));
    let found = list.find(text, lang);
    let mut wrong = check(J::Array(found.iter().map(|f| json!([f.text, f.ids, f.how])).collect()), &c["want"]);
    wrong.extend(check(J::String(list.write(text, lang)), &c["written"]));
    wrong
}

#[test]
fn two_people() {
    run("two_people", |_, c| found_and_written(c));
}

#[test]
fn languages() {
    run("languages", |_, c| found_and_written(c));
}

#[test]
fn two_ears() {
    run("two_ears", |_, c| check(doubts(&own_list(c), s(c, "ear1"), s(c, "ear2"), s(c, "lang")), &c["doubts"]));
}

/// One search of a line is enough to compare it and to write it.
#[test]
fn a_line_is_searched_once() {
    let d = data();
    let list = names(&d);
    for c in ["compare", "two_ears"].iter().flat_map(|section| d[*section].as_array().expect("section")) {
        let own = c["list"].is_array().then(|| own_list(c));
        let list = own.as_ref().unwrap_or(&list);
        let (id, ear1, ear2, lang) = (s(c, "id"), s(c, "ear1"), s(c, "ear2"), s(c, "lang"));
        let (one, two) = (list.search(ear1, lang), list.search(ear2, lang));
        assert_eq!(one.compare(&two), list.compare(ear1, ear2, lang), "{id}");
        assert_eq!(two.compare(&one), list.compare(ear2, ear1, lang), "{id}");
        for (line, text) in [(&one, ear1), (&two, ear2)] {
            assert_eq!(line.found(), list.find(text, lang), "{id}");
            assert_eq!(line.write(), list.write_with_map(text, lang), "{id}");
        }
    }
}

/// The names the code asks for: one name in all its spellings is the same, whichever of them is on the list, and two names
/// of a row are never the same, whether one of them is on the list or both.
#[test]
fn known_names() {
    let d = data();
    let rows = |key: &str| d[key].as_array().unwrap_or_else(|| panic!("{key} is a list")).clone();
    let several: Vec<Vec<String>> = rows("never_the_same").iter().map(madad_core::data::strings).collect();
    let single: Vec<Vec<String>> =
        rows("one_name").iter().map(|name| vec![name.as_str().expect("a string").to_string()]).collect();
    let (mut wrong, mut pairs, mut places): (Vec<String>, usize, HashMap<&str, usize>) = (Vec::new(), 0, HashMap::new());
    for (n, row) in several.iter().chain(&single).enumerate() {
        let people: Vec<Vec<&str>> = row.iter().map(|name| name.split(' ').collect()).collect();
        assert!(people.iter().flatten().all(|w| !w.is_empty()), "{row:?}: one space between two spellings");
        assert!(n >= several.len() || people.len() > 1, "{row:?}: one name only");
        for &a in people.iter().flatten() {
            assert_eq!(*places.entry(a).or_insert(n), n, "{a} stands in two rows");
        }
        for (k, one) in people.iter().enumerate() {
            for &a in one {
                for &b in one.iter().filter(|b| **b != a) {
                    wrong.extend(heard("person", a, b, true));
                    pairs += 1;
                }
                // a word of two names is written the same for both (حميد: Hameed, Humaid)
                for &b in people[k + 1..].iter().filter(|two| !two.contains(&a)).flatten().filter(|b| !one.contains(b)) {
                    wrong.extend(heard("person", a, b, false));
                    wrong.extend(heard("person", b, a, false));
                    let (lang, line, other) = sentences(a, b);
                    let list = list_of("person", &[a, b]);
                    let both = [doubts(&list, &line, &other, lang), doubts(&list, &other, &line, lang)];
                    if both != [json!([[a, b]]), json!([[b, a]])] {
                        wrong.push(format!("list {a} and {b}: doubts {both:?}"));
                    }
                    for text in [&line, &other] {
                        if list.write(text, lang) != *text {
                            wrong.push(format!("list {a} and {b}: {text:?} became {:?}", list.write(text, lang)));
                        }
                    }
                    pairs += 1;
                }
            }
        }
    }
    println!(
        "known names: {} rows of two and more, {} of one, {} words, {pairs} pairs",
        several.len(),
        single.len(),
        places.len()
    );
    assert!(several.len() > 100 && single.len() > 50);
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

#[test]
fn ordinary_words_are_plain_words() {
    let d = data();
    let words = strings(&d, "ordinary_words");
    assert!(words.len() > 300 && words.is_sorted_by(|a, b| a < b), "sorted, each word once");
    assert!(words.iter().all(|w| w.chars().all(|c| c.is_alphabetic() && !c.is_uppercase() || arabic(w))), "small letters");
}

/// The characters of a text from one position up to another.
fn cut(text: &str, (from, to): (usize, usize)) -> String {
    text.chars().skip(from).take(to - from).collect()
}

/// A position in characters of the first place where `words` stand in `text`.
fn position(text: &str, words: &str) -> (usize, usize) {
    let at = text.find(words).unwrap_or_else(|| panic!("{words} stands in {text}"));
    let from = text[..at].chars().count();
    (from, from + words.chars().count())
}

/// The old text with every change of the map made again must be the new text.
fn map_is_right(old: &str, new: &Written) -> bool {
    let (mut text, mut at) = (String::new(), 0);
    for c in &new.changes {
        text += &cut(old, (at, c.from.0));
        if text.chars().count() != c.to.0 {
            return false;
        }
        text += &cut(&new.text, c.to);
        at = c.from.1;
    }
    text += &cut(old, (at, old.chars().count()));
    text == new.text
}

#[test]
fn places() {
    run("places", |list, c| {
        let (text, lang) = (s(c, "text"), s(c, "lang"));
        let new = list.write_with_map(text, lang);
        let mut wrong = check(J::String(new.text.clone()), &c["want"]);
        for pair in c["places"].as_array().expect("places") {
            let (from, to) = position(text, pair[0].as_str().expect("words"));
            let got = cut(&new.text, new.place(from, to));
            if got != pair[1] {
                wrong.push(format!("{} landed on {got:?}, want {}", pair[0], pair[1]));
            }
        }
        wrong
    });
}

/// `write` and `write_with_map` give the same text for every text of the table, and the map leads from one to the other.
#[test]
fn every_line_has_a_right_map() {
    let d = data();
    let list = names(&d);
    let (mut lines, mut changed) = (0, 0);
    for section in ["find", "write", "compare", "two_people", "two_ears", "languages", "ordinary", "places"] {
        for c in d[section].as_array().expect("section") {
            let own = c["list"].is_array().then(|| own_list(c));
            let list = own.as_ref().unwrap_or(&list);
            for text in ["text", "ear1", "ear2"].iter().filter_map(|k| c[*k].as_str()) {
                let new = list.write_with_map(text, s(c, "lang"));
                assert_eq!(new.text, list.write(text, s(c, "lang")), "{}", s(c, "id"));
                assert!(map_is_right(text, &new), "{}: {new:?}", s(c, "id"));
                lines += 1;
                changed += usize::from(!new.changes.is_empty());
            }
        }
    }
    println!("{lines} lines, {changed} with a name in another spelling");
    assert!(changed > 10);
}

/// Text that no list or line should hold, as a name and as a line: nothing may panic.
#[test]
fn odd_text_never_panics() {
    #[rustfmt::skip]
    let odd = [
        "", " ", "-", "'", "’", "ء", "ى", "ة", "ال", "الل", "ـــ", "ًٌٍ", "a", "A", "aa", "ee", "eee", "y", "w", "h", "ooooooooooooooooooo",
        "aeiouyaeiouyaeiouy", "Yyyy Wwww", "Hh", "qu", "que", "Al", "al al", "Abdul", "abdl", "Abdel-", "عبد", "é", "ÉÉ", "İi̇", "ẞß",
        "👍🏽", "👨‍👩‍👧", "\u{200f}خالد\u{200f}", "\0", "\n", "7", "٧", "7a", "a7", ".", "؟", "ﷺ", "ﻻ", "𝒜lice", "ख़ालिद", "Халид", "哈立德",
        "Khalid\u{301}", "Mʼbeki", "O'Brien", "x-y-z", "…", "\u{feff}",
    ];
    for (n, (lang, kind)) in
        [("en", "person"), ("ar", "person"), ("ur", "company"), ("ur-Latn", "person"), ("xx", "place")].into_iter().enumerate()
    {
        let list = list_of(kind, &odd);
        for a in odd {
            for b in odd.iter().skip(n).step_by(5) {
                let line = format!("{a}{b} {b} {a}");
                let new = list.write_with_map(&line, lang);
                assert!(map_is_right(&line, &new), "{line:?}");
                let end = line.chars().count() + 2;
                for at in 0..end {
                    let (from, to) = new.place(at, end - at);
                    assert!(from <= to, "{line:?}");
                }
                list.compare(&line, b, lang);
            }
        }
    }
}

#[test]
fn ordinary() {
    run("ordinary", |_, c| {
        let (text, lang) = (s(c, "text"), s(c, "lang"));
        let list = list_of("person", &strings(c, "list"));
        let found: Vec<String> = list.find(text, lang).into_iter().map(|f| f.text).collect();
        let mut wrong = check(json!(found), &json!([]));
        wrong.extend(check(J::String(list.write(text, lang)), &c["text"]));
        wrong
    });
}
