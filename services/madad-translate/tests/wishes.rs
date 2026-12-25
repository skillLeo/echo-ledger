//! A wish that comes out of the translation as a deal, and a deal that comes out as a wish: "we want to sign" is no "we signed". When
//! one engine writes it, a second one is asked, and a right translation goes through at once. All sentences are invented.

mod common;

use common::{DIRECTIONS, table, text, texts};
use madad_core::names::NameList;
use madad_translate::suspicion;
use serde_json::Value as J;

/// What was measured of one kind of pairs.
#[derive(Default)]
struct Count {
    all: usize,
    bad: Vec<String>,
}

impl Count {
    /// `is_right`: the answer says what the line says, so nobody has to ask.
    fn put(&mut self, line: &str, from: &str, answer: &str, to: &str, is_right: bool) {
        self.all += 1;
        let found = suspicion(line, None, answer, from, to, &NameList::new(&[]));
        if found.is_none() != is_right {
            self.bad.push(format!("{from}-{to} {found:?}: {line} | {answer}"));
        }
    }

    #[track_caller]
    fn is_clean(&self, what: &str, least: usize) {
        println!("{what}: {} of {}", self.bad.len(), self.all);
        let some: Vec<_> = self.bad.iter().take(20).map(String::as_str).collect();
        assert!(self.bad.is_empty(), "{what}: {} of {}\n{}", self.bad.len(), self.all, some.join("\n"));
        assert!(self.all >= least, "{what}: only {} pairs", self.all);
    }
}

/// Every sentence of one kind of wish about one deed.
fn wishes(table: &J, kind: &str, deed: &J, lang: &str) -> Vec<String> {
    let forms: Vec<(String, &str)> = deed[lang].as_object().expect("the forms").iter().filter_map(|(name, form)| Some((format!("{{{name}}}"), form.as_str()?))).collect();
    let with_deed = |wish: &str| forms.iter().fold(wish.to_string(), |wish, (name, form)| wish.replace(name, form));
    texts(&table["kinds"][kind][lang]).into_iter().map(with_deed).collect()
}

/// Seven ways to wish, plan or promise and seven deeds, each with each and in every direction.
#[test]
fn a_wish_is_no_deed_and_a_deed_is_no_wish() {
    let table = table("wish_family.json");
    let kinds: Vec<&String> = table["kinds"].as_object().expect("kinds").keys().collect();
    let (mut right, mut wished, mut done) = (Count::default(), Count::default(), Count::default());
    for (from, to) in DIRECTIONS {
        for deed in table["deeds"].as_object().expect("deeds").values() {
            let (line_done, answer_done) = (texts(&deed[from]["done"]), texts(&deed[to]["done"]));
            for line in &line_done {
                answer_done.iter().for_each(|answer| right.put(line, from, answer, to, true));
            }
            for kind in &kinds {
                let (lines, answers) = (wishes(&table, kind, deed, from), wishes(&table, kind, deed, to));
                assert!(!lines.is_empty() && !lines.iter().chain(&answers).any(|text| text.contains('{')), "{kind} {from}-{to}");
                for line in &lines {
                    answers.iter().for_each(|answer| right.put(line, from, answer, to, true));
                    answer_done.iter().for_each(|answer| wished.put(line, from, answer, to, false));
                }
                for line in &line_done {
                    answers.iter().for_each(|answer| done.put(line, from, answer, to, false));
                }
            }
        }
    }
    wished.is_clean("wishes that come out as done", 3_000);
    done.is_clean("deeds that come out as a wish", 3_000);
    right.is_clean("right ones that ask a second engine", 2_500);
}

/// The wishes of the shared table (its rows with a W) the other way round: the wrong translation is the line, and it says that it is
/// done. The wish itself is no translation of it.
#[test]
fn the_wishes_of_the_table_the_other_way_round() {
    let table = table("translation_cases.json");
    let (mut wrong, mut wishes) = (Count::default(), 0);
    for row in table["cases"].as_array().expect("cases").iter().filter(|row| text(row, "id").starts_with('W')) {
        let is_right = row["asks"].is_null() && row["check"].is_null();
        wishes += usize::from(is_right);
        if !is_right {
            wrong.put(text(row, "translation"), text(row, "to"), text(row, "source"), text(row, "lang"), false);
        }
    }
    wrong.is_clean("the wishes of the table the other way round", 112);
    assert_eq!(wishes, wrong.all + 24, "each has a right translation, and 24 lines have only that");
}
